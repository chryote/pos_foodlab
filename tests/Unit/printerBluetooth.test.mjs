import test from 'node:test';
import assert from 'node:assert/strict';

function createMockCharacteristic({
    uuid,
    write = false,
    writeWithoutResponse = false,
    onWriteWithoutResponse,
    onWriteWithResponse,
}) {
    return {
        uuid,
        properties: { write, writeWithoutResponse },
        async writeValueWithoutResponse(chunk) {
            if (onWriteWithoutResponse) {
                return onWriteWithoutResponse(chunk);
            }
        },
        async writeValueWithResponse(chunk) {
            if (onWriteWithResponse) {
                return onWriteWithResponse(chunk);
            }
        },
        async writeValue(chunk) {
            if (onWriteWithResponse) {
                return onWriteWithResponse(chunk);
            }
        },
    };
}

function createMockBluetoothDevice({
    name = 'RPP02N-BLE',
    services = [],
    connectImpl,
}) {
    const listeners = new Map();
    const gatt = {
        connected: false,
        connectCalls: 0,
        disconnectCalls: 0,
        async connect() {
            this.connectCalls += 1;
            if (connectImpl) {
                await connectImpl(this);
            } else {
                this.connected = true;
            }
            return this;
        },
        disconnect() {
            this.disconnectCalls += 1;
            this.connected = false;
            for (const fn of listeners.get('gattserverdisconnected') ?? []) {
                fn({ target: device });
            }
        },
        async getPrimaryServices() {
            if (!this.connected) {
                const err = new Error('GATT Server is disconnected. Cannot retrieve services.');
                err.name = 'NetworkError';
                throw err;
            }
            return services;
        },
    };

    const device = {
        name,
        gatt,
        addEventListener(type, fn) {
            if (!listeners.has(type)) listeners.set(type, new Set());
            listeners.get(type).add(fn);
        },
        removeEventListener(type, fn) {
            listeners.get(type)?.delete(fn);
        },
        emitDisconnect() {
            gatt.connected = false;
            for (const fn of listeners.get('gattserverdisconnected') ?? []) {
                fn({ target: device });
            }
        },
    };

    return device;
}

const printerSettings = {
    mode: 'bluetooth',
    width: 58,
    cashDrawer: false,
    drawerPin: 0,
};

let currentDevice = null;
let requestDeviceCalls = 0;

Object.defineProperty(globalThis, 'navigator', {
    configurable: true,
    value: {
        bluetooth: {
            async requestDevice() {
                requestDeviceCalls += 1;
                return currentDevice;
            },
        },
    },
});

const {
    pairPrinter,
    pairedPrinterName,
    printReceipt,
    sampleReceipt,
} = await import('../../resources/js/lib/printer.js');

test('pairPrinter retries transient GATT disconnect and picks the known printer TX characteristic', async () => {
    requestDeviceCalls = 0;
    let attempts = 0;
    const wrongChunks = [];
    const txChunks = [];

    const genericService = {
        uuid: '00001800-0000-1000-8000-00805f9b34fb',
        async getCharacteristics() {
            return [
                createMockCharacteristic({
                    uuid: '00002a00-0000-1000-8000-00805f9b34fb',
                    write: true,
                    onWriteWithResponse: (c) => wrongChunks.push(c),
                }),
            ];
        },
    };

    const isscService = {
        uuid: '49535343-fe7d-4ae5-8fa9-9fafd205e455',
        async getCharacteristics() {
            return [
                createMockCharacteristic({
                    uuid: '49535343-1e4d-4bd9-ba61-23c647249616',
                    write: true,
                    onWriteWithResponse: (c) => wrongChunks.push(c),
                }),
                createMockCharacteristic({
                    uuid: '49535343-8841-43f4-a8d4-ecbe34729bb3',
                    writeWithoutResponse: true,
                    write: true,
                    onWriteWithoutResponse: (c) => txChunks.push(Buffer.from(c)),
                }),
            ];
        },
    };

    currentDevice = createMockBluetoothDevice({
        name: 'Galaxy-Printer-58',
        services: [genericService, isscService],
        connectImpl: async (gatt) => {
            attempts += 1;
            if (attempts === 1) {
                const err = new Error('Connection attempt failed.');
                err.name = 'NetworkError';
                throw err;
            }
            gatt.connected = true;
        },
    });

    const name = await pairPrinter('bluetooth');
    assert.equal(name, 'Galaxy-Printer-58');
    assert.equal(pairedPrinterName('bluetooth'), 'Galaxy-Printer-58');
    assert.equal(attempts, 2);

    await printReceipt(sampleReceipt(), 'Outlet Kopi', printerSettings);
    assert.equal(wrongChunks.length, 0);
    assert.ok(txChunks.length > 5);
    for (const chunk of txChunks) {
        assert.ok(chunk.length > 0 && chunk.length <= 20, `Chunk exceeded 20 bytes: ${chunk.length}`);
    }
    const payload = Buffer.concat(txChunks).toString('latin1');
    assert.match(payload, /INV-UJI-0001/);
});

test('printReceipt automatically reconnects without re-picking after idle gattserverdisconnected', async () => {
    const txChunks = [];
    const service = {
        uuid: '000018f0-0000-1000-8000-00805f9b34fb',
        async getCharacteristics() {
            return [
                createMockCharacteristic({
                    uuid: '00002af1-0000-1000-8000-00805f9b34fb',
                    writeWithoutResponse: true,
                    onWriteWithoutResponse: (c) => txChunks.push(Buffer.from(c)),
                }),
            ];
        },
    };

    currentDevice = createMockBluetoothDevice({
        name: 'RPP02N',
        services: [service],
    });

    await pairPrinter('bluetooth');
    const pickerCountAfterPair = requestDeviceCalls;

    // Simulasi Samsung Galaxy Tab memutus koneksi GATT saat idle sebelum Uji Cetak
    currentDevice.emitDisconnect();
    assert.equal(currentDevice.gatt.connected, false);

    await printReceipt(sampleReceipt(), 'Outlet Kopi', printerSettings);
    assert.equal(requestDeviceCalls, pickerCountAfterPair);
    assert.equal(currentDevice.gatt.connectCalls, 2);
    assert.ok(txChunks.length > 0);
});

test('printReceipt retries automatically when stale GATT throws disconnect on first byte and falls back on NotSupportedError', async () => {
    let firstWrite = true;
    const txChunks = [];
    const service = {
        uuid: '0000ff00-0000-1000-8000-00805f9b34fb',
        async getCharacteristics() {
            return [
                createMockCharacteristic({
                    uuid: '0000ff02-0000-1000-8000-00805f9b34fb',
                    writeWithoutResponse: true,
                    write: true,
                    onWriteWithoutResponse: async () => {
                        if (firstWrite) {
                            firstWrite = false;
                            const err = new Error('GATT Server is disconnected.');
                            err.name = 'NetworkError';
                            throw err;
                        }
                        const notSup = new Error('Not supported');
                        notSup.name = 'NotSupportedError';
                        throw notSup;
                    },
                    onWriteWithResponse: async (c) => {
                        txChunks.push(Buffer.from(c));
                    },
                }),
            ];
        },
    };

    currentDevice = createMockBluetoothDevice({
        name: 'XP-58IIH',
        services: [service],
    });

    await pairPrinter('bluetooth');
    await printReceipt(sampleReceipt(), 'Outlet Kopi', printerSettings);

    assert.equal(currentDevice.gatt.connectCalls, 2);
    assert.ok(txChunks.length > 5);
    for (const chunk of txChunks) {
        assert.ok(chunk.length <= 20);
    }
});

test('mid-stream GATT disconnect does not duplicate print and surfaces clear Indonesian error', async () => {
    let writes = 0;
    const service = {
        uuid: '000018f0-0000-1000-8000-00805f9b34fb',
        async getCharacteristics() {
            return [
                createMockCharacteristic({
                    uuid: '00002af1-0000-1000-8000-00805f9b34fb',
                    writeWithoutResponse: true,
                    onWriteWithoutResponse: async () => {
                        writes += 1;
                        if (writes === 3) {
                            const err = new Error('GATT Server is disconnected.');
                            err.name = 'NetworkError';
                            throw err;
                        }
                    },
                }),
            ];
        },
    };

    currentDevice = createMockBluetoothDevice({
        name: 'XP-58-Drop',
        services: [service],
    });

    await pairPrinter('bluetooth');
    await assert.rejects(
        () => printReceipt(sampleReceipt(), 'Outlet Kopi', printerSettings),
        /Koneksi Bluetooth ke printer terputus \(GATT disconnected\)/
    );
    assert.equal(writes, 3);
});

test('failed initial pairing clears paired device state and surfaces clear Indonesian error', async () => {
    currentDevice = createMockBluetoothDevice({
        name: 'Offline-Printer',
        services: [],
        connectImpl: async () => {
            const err = new Error('GATT Server is disconnected.');
            err.name = 'NetworkError';
            throw err;
        },
    });

    await assert.rejects(
        () => pairPrinter('bluetooth'),
        /Gagal terhubung ke printer Bluetooth \(GATT disconnected\)/
    );
    assert.equal(pairedPrinterName('bluetooth'), null);
});
