import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../public/js/stock-alerts.js', import.meta.url), 'utf8');

function createStockAlerts() {
    const stored = new Map();
    const notifications = [];
    let soundCount = 0;

    class MockNotification {
        static permission = 'granted';

        constructor(title, options) {
            notifications.push({ title, ...options });
        }
    }

    class MockAudioContext {
        state = 'running';
        currentTime = 0;
        destination = {};

        createOscillator() {
            return {
                frequency: { setValueAtTime() {} },
                connect() {},
                start() {
                    soundCount += 1;
                },
                stop() {},
            };
        }

        createGain() {
            return {
                gain: {
                    setValueAtTime() {},
                    exponentialRampToValueAtTime() {},
                },
                connect() {},
            };
        }
    }

    const localStorage = {
        getItem(key) {
            return stored.get(key) ?? null;
        },
        setItem(key, value) {
            stored.set(key, String(value));
        },
        removeItem(key) {
            stored.delete(key);
        },
    };
    const window = { AudioContext: MockAudioContext, Notification: MockNotification };

    runInNewContext(source, {
        JSON,
        Map,
        Notification: MockNotification,
        console,
        localStorage,
        window,
    });

    localStorage.setItem('pos_foodlab_stock_alert_sound', 'true');

    return {
        alerts: window.posFoodlabStockAlerts,
        localStorage,
        notifications,
        soundCount: () => soundCount,
    };
}

test('notifies and plays sound for new low stock and escalation to empty, without repeats', () => {
    const { alerts, notifications, soundCount } = createStockAlerts();
    const lowStock = [{
        key: '1:2',
        ingredient: 'Susu',
        outlet: 'Outlet A',
        stock: 2,
        minimum: 5,
        unit: 'liter',
        status: 'menipis',
    }];

    alerts.handleLowStock(lowStock);
    alerts.handleLowStock(lowStock);

    assert.equal(notifications.length, 1);
    assert.equal(notifications[0].title, 'Stok menipis di Outlet A');
    assert.equal(notifications[0].body, 'Susu: 2 liter. Minimum 5 liter.');
    assert.equal(soundCount(), 1);

    alerts.handleLowStock([{ ...lowStock[0], stock: 0, status: 'habis' }]);
    alerts.handleLowStock([{ ...lowStock[0], stock: 0, status: 'habis' }]);

    assert.equal(notifications.length, 2);
    assert.equal(notifications[1].title, 'Stok habis di Outlet A');
    assert.equal(notifications[1].body, 'Susu: 0 liter. Minimum 5 liter.');
    assert.equal(soundCount(), 2);
});

test('identifies out-of-stock items without a configured minimum', () => {
    const { alerts, notifications } = createStockAlerts();

    alerts.handleLowStock([{
        key: '1:3',
        ingredient: 'Sirup',
        outlet: 'Outlet A',
        stock: 0,
        minimum: null,
        unit: 'botol',
        status: 'habis',
    }]);

    assert.equal(notifications[0].title, 'Stok habis di Outlet A');
    assert.equal(notifications[0].body, 'Sirup: 0 botol. Minimum belum diatur.');
});

test('upgrades a legacy active alert to an explicit out-of-stock notification', () => {
    const { alerts, localStorage, notifications } = createStockAlerts();
    localStorage.setItem('pos_foodlab_stock_alert_active', JSON.stringify(['1:3']));

    alerts.handleLowStock([{
        key: '1:3',
        ingredient: 'Sirup',
        outlet: 'Outlet A',
        stock: 0,
        minimum: null,
        unit: 'botol',
        status: 'habis',
    }]);

    assert.equal(notifications.length, 1);
    assert.equal(notifications[0].title, 'Stok habis di Outlet A');
});
