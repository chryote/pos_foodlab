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
    id = 'mock-bt-id-1',
    name = 'RPP02N-BLE',
    services = [],
    connectImpl,
    getPrimaryServicesImpl,
    getPrimaryServiceImpl,
    watchAdvertisementsImpl,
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
            if (getPrimaryServicesImpl) {
                return getPrimaryServicesImpl(this);
            }
            return services;
        },
        async getPrimaryService(uuid) {
            if (!this.connected) {
                const err = new Error('GATT Server is disconnected. Cannot retrieve service.');
                err.name = 'NetworkError';
                throw err;
            }
            if (getPrimaryServiceImpl) {
                return getPrimaryServiceImpl(uuid, this);
            }
            const found = services.find((s) => s.uuid?.toLowerCase() === uuid.toLowerCase());
            if (!found) {
                const err = new Error(`No Services matching UUID ${uuid} found in Device.`);
                err.name = 'NotFoundError';
                throw err;
            }
            return found;
        },
    };

    const device = {
        id,
        name,
        gatt,
        watchAdvertisementsCalls: 0,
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
        ...(watchAdvertisementsImpl
            ? {
                  async watchAdvertisements(options) {
                      device.watchAdvertisementsCalls += 1;
                      await watchAdvertisementsImpl(device, listeners, options);
                  },
              }
            : {}),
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
let permittedDevices = [];
let requestDeviceCalls = 0;
let requestDeviceError = null;
const postedLogs = [];
const storageMap = new Map();

Object.defineProperty(globalThis, 'localStorage', {
    configurable: true,
    value: {
        getItem: (key) => (storageMap.has(key) ? storageMap.get(key) : null),
        setItem: (key, val) => storageMap.set(key, String(val)),
        removeItem: (key) => storageMap.delete(key),
    },
});

Object.defineProperty(globalThis, 'navigator', {
    configurable: true,
    value: {
        userAgent: 'Mozilla/5.0 (Linux; Android 14; SM-X200) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        platform: 'Linux armv81',
        language: 'id-ID',
        onLine: true,
        bluetooth: {
            async getDevices() {
                return permittedDevices;
            },
            async requestDevice() {
                requestDeviceCalls += 1;
                if (requestDeviceError) {
                    const err = requestDeviceError;
                    requestDeviceError = null;
                    throw err;
                }
                return currentDevice;
            },
        },
    },
});

Object.defineProperty(globalThis, 'document', {
    configurable: true,
    value: {
        cookie: 'XSRF-TOKEN=test-xsrf-token',
    },
});

globalThis.fetch = async (url, options) => {
    postedLogs.push({ url, options, body: JSON.parse(options.body) });
    return { ok: true, status: 201 };
};

const {
    pairPrinter,
    pairedPrinterName,
    restoreBluetoothPrinter,
    printReceipt,
    sampleReceipt,
    loadPrinterSettings,
    isAndroidPosShell,
    closingReceiptLines,
    buildClosingEscPos,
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

    postedLogs.length = 0;
    await pairPrinter('bluetooth');
    await assert.rejects(
        () => printReceipt(sampleReceipt(), 'Outlet Kopi', printerSettings),
        /Koneksi Bluetooth ke printer terputus \(GATT disconnected\)/
    );
    assert.equal(writes, 3);

    await new Promise((r) => setTimeout(r, 20));
    assert.equal(postedLogs.length, 1);
    const report = postedLogs[0].body;
    assert.equal(report.operation, 'test_print');
    assert.equal(report.printer_name, 'XP-58-Drop');
    assert.equal(report.bytes_sent, 40);
    assert.ok(report.bytes_total > 40);
    assert.ok(report.handshake.some((s) => s.step === 'write_error' && s.status === 'error'));
});

test('failed initial pairing clears paired device state and surfaces clear Indonesian error', async () => {
    postedLogs.length = 0;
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

    await new Promise((r) => setTimeout(r, 20));
    assert.equal(postedLogs.length, 1);
    const report = postedLogs[0];
    assert.equal(report.url, '/pos/printer-logs');
    assert.equal(report.options.headers['X-XSRF-TOKEN'], 'test-xsrf-token');
    assert.equal(report.body.mode, 'bluetooth');
    assert.equal(report.body.operation, 'pair');
    assert.equal(report.body.printer_name, 'Offline-Printer');
    assert.equal(report.body.metrics.connectAttempts, 3);
    assert.equal(report.body.metrics.rawErrorName, 'NetworkError');
    assert.equal(report.body.metrics.rawErrorMessage, 'GATT Server is disconnected.');
    assert.match(report.body.device_info.userAgent, /Android 14; SM-X200/);
    assert.ok(report.body.handshake.some((s) => s.step === 'gatt_connect' && s.status === 'error'));
});

test('cancelling Bluetooth device picker does not post a failure log', async () => {
    postedLogs.length = 0;
    const cancelErr = new Error('User cancelled the requestDevice() chooser.');
    cancelErr.name = 'NotFoundError';
    requestDeviceError = cancelErr;

    await assert.rejects(() => pairPrinter('bluetooth'), /User cancelled/);
    await new Promise((r) => setTimeout(r, 20));
    assert.equal(postedLogs.length, 0);
});

test('restoreBluetoothPrinter reconnects saved RPPO2N via getDevices and watchAdvertisements without picker popup', async () => {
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

    const restoredDevice = createMockBluetoothDevice({
        id: 'rppo2n-saved-id',
        name: 'RPPO2N',
        services: [service],
        watchAdvertisementsImpl: async (dev, listeners) => {
            setTimeout(() => {
                for (const fn of listeners.get('advertisementreceived') ?? []) {
                    fn({ device: dev });
                }
            }, 10);
        },
    });

    storageMap.set('pos.printer.bt', JSON.stringify({ id: 'rppo2n-saved-id', name: 'RPPO2N' }));
    permittedDevices = [restoredDevice];
    const pickerCallsBefore = requestDeviceCalls;

    const restoredName = await restoreBluetoothPrinter();
    assert.equal(restoredName, 'RPPO2N');
    assert.equal(pairedPrinterName('bluetooth'), 'RPPO2N');

    await printReceipt(sampleReceipt(), 'Outlet Kopi', printerSettings);
    assert.equal(requestDeviceCalls, pickerCallsBefore);
    assert.equal(restoredDevice.watchAdvertisementsCalls, 1);
    assert.ok(txChunks.length > 0);
});

test('getPrimaryServices timeout falls back to direct getPrimaryService probing on attempt 2 and recovers', async () => {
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
        id: 'rppo2n-probe-recover',
        name: 'RPPO2N',
        services: [service],
        getPrimaryServicesImpl: () => new Promise(() => {}), // hangs indefinitely
    });

    const name = await pairPrinter('bluetooth');
    assert.equal(name, 'RPPO2N');
    assert.equal(currentDevice.gatt.connectCalls, 2);

    await printReceipt(sampleReceipt(), 'Outlet Kopi', printerSettings);
    assert.ok(txChunks.length > 0);
});

test('stalled GATT service discovery times out quickly (~12s total) with Android/RPPO2N unpair and USB/RawBT hint', async () => {
    postedLogs.length = 0;
    const started = Date.now();

    currentDevice = createMockBluetoothDevice({
        id: 'rppo2n-stalled-gatt',
        name: 'RPPO2N',
        services: [],
        getPrimaryServicesImpl: () => new Promise(() => {}),
        getPrimaryServiceImpl: () => new Promise(() => {}),
    });

    await assert.rejects(
        () => pairPrinter('bluetooth'),
        /Unpair.*Pengaturan Bluetooth Android.*USB.*RawBT/i
    );

    const elapsedMs = Date.now() - started;
    assert.ok(elapsedMs < 20000, `Expected fast timeout under 20s, took ${elapsedMs}ms`);
    assert.equal(currentDevice.gatt.connectCalls, 2);

    await new Promise((r) => setTimeout(r, 20));
    assert.equal(postedLogs.length, 1);
    const report = postedLogs[0].body;
    assert.equal(report.metrics.discoveryTimedOut, true);
    assert.ok(report.handshake.some((s) => s.step === 'get_primary_services' && s.status === 'timeout'));
});

test('Android WebView PosAndroidPrinter bridge defaults to bluetooth, prints via SPP base64, and logs errors', async () => {
    postedLogs.length = 0;
    storageMap.clear();
    const printedPayloads = [];
    let bridgeShouldFail = false;

    globalThis.window = {
        isSecureContext: true,
        screen: { width: 1007, height: 601 },
        devicePixelRatio: 1.33,
        PosAndroidPrinter: {
            isAvailable: () => true,
            getPrinterName: () => 'RPPO2N',
            selectPrinter: () => 'RPPO2N',
            getDeviceInfo: () => JSON.stringify({
                manufacturer: 'samsung',
                model: 'SM-T295',
                androidRelease: '10',
                printerName: 'RPPO2N',
                printerAddress: '00:11:22:33:44:55',
            }),
            printBase64: (b64) => {
                if (bridgeShouldFail) {
                    return '__ERR__:Gagal mengirim struk ke RPPO2N (Broken pipe).';
                }
                printedPayloads.push(Buffer.from(b64, 'base64'));
                return 'OK';
            },
        },
    };

    try {
        assert.equal(isAndroidPosShell(), true);
        assert.equal(loadPrinterSettings('preview').mode, 'bluetooth');
        assert.equal(await restoreBluetoothPrinter(), 'RPPO2N');
        assert.equal(pairedPrinterName('bluetooth'), 'RPPO2N');
        assert.equal(await pairPrinter('bluetooth'), 'RPPO2N');

        await printReceipt(sampleReceipt(), 'Outlet Kopi', printerSettings);
        assert.equal(printedPayloads.length, 1);
        assert.match(printedPayloads[0].toString('latin1'), /INV-UJI-0001/);

        bridgeShouldFail = true;
        await assert.rejects(
            () => printReceipt(sampleReceipt(), 'Outlet Kopi', printerSettings),
            /Gagal mengirim struk ke RPPO2N/
        );
        await new Promise((r) => setTimeout(r, 20));
        assert.equal(postedLogs.length, 1);
        assert.equal(postedLogs[0].body.device_info.androidShell.model, 'SM-T295');
        assert.equal(postedLogs[0].body.metrics.rawErrorName, 'AndroidSppError');
    } finally {
        delete globalThis.window;
    }
});

test('closing receipt prints the mapped cash totals and every menu covered by coupon orders', async () => {
    const receipt = {
        shiftId: 7,
        openedAt: '2026-12-22T08:03:00+07:00',
        closedAt: '2026-12-22T21:57:00+07:00',
        modalAwal: 100000,
        pengeluaran: 20000,
        tunaiSales: 212000,
        qrisSales: 562000,
        kasSistem: 292000,
        kasFisik: 854000,
        kuponNominal: 71000,
        kuponMenuItems: [
            { name: '2 Matcha Oat', total: 50000 },
            { name: '1 Teh Tarik', total: 21000 },
        ],
        jumlahTransaksi: 51,
        jumlahDibatalkan: 1,
    };

    const rows = closingReceiptLines(
        receipt,
        'Ossi Tea Babarsari',
        'Kasir Babarsari',
        32,
        { footerLines: ['Jangan cetak footer ini'] },
    );
    const preview = rows.map((row) => row.text).join('\n');

    assert.match(preview, /Modal Awal.*Rp100\.000/);
    assert.match(preview, /Pengeluaran.*Rp20\.000/);
    assert.match(preview, /Tunai.*Rp212\.000/);
    assert.match(preview, /QRIS.*Rp562\.000/);
    assert.match(preview, /Total uang.*Rp874\.000/);
    assert.match(preview, /Total Omset.*Rp774\.000/);
    assert.match(preview, /SALDO TUNAI.*Rp192\.000/);
    assert.match(preview, /SALDO QRIS.*Rp562\.000/);
    assert.match(preview, /Total Saldo.*Rp754\.000/);
    assert.match(preview, /2 Matcha Oat.*Rp50\.000/);
    assert.match(preview, /1 Teh Tarik.*Rp21\.000/);
    assert.doesNotMatch(preview, /Kas Masuk|Kas Keluar|Penerimaan Kasir|Saldo Akhir|Jangan cetak footer ini/);
    const totalUangIndex = rows.findIndex((row) => row.text.startsWith('Total uang'));
    const totalOmsetIndex = rows.findIndex((row) => row.text.startsWith('Total Omset'));
    const saldoTunaiIndex = rows.findIndex((row) => row.text.startsWith('SALDO TUNAI'));
    assert.equal(totalOmsetIndex, totalUangIndex + 1);
    assert.equal(rows[totalOmsetIndex + 1].text, '-'.repeat(32));
    assert.equal(rows[saldoTunaiIndex + 1].text, '-'.repeat(32));
    assert.ok(rows[saldoTunaiIndex + 2].text.startsWith('SALDO QRIS'));
    const saldoTunaiRow = rows.find((row) => row.text.startsWith('SALDO TUNAI'));
    assert.deepEqual(saldoTunaiRow.segments.map((segment) => segment.bold), [true, false, true]);

    const printed = Buffer.from(await buildClosingEscPos(receipt, 'Ossi Tea Babarsari', 'Kasir Babarsari')).toString('latin1');
    assert.match(printed, /2 Matcha Oat/);
    assert.match(printed, /Total uang/);

    const noCouponRows = closingReceiptLines(
        { ...receipt, kuponNominal: 0, kuponMenuItems: [] },
        'Ossi Tea Babarsari',
        'Kasir Babarsari',
        32,
    );
    assert.match(noCouponRows.find((row) => row.text.startsWith('Kupon')).text, /^Kupon +0$/);
});
