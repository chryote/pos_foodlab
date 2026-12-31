(() => {
    const soundPreferenceKey = 'pos_foodlab_stock_alert_sound';
    const activeAlertsKey = 'pos_foodlab_stock_alert_active';

    function soundEnabled() {
        return localStorage.getItem(soundPreferenceKey) === 'true';
    }

    function permissionState() {
        return 'Notification' in window ? Notification.permission : 'unsupported';
    }

    async function requestPermission() {
        if (!('Notification' in window)) {
            return 'unsupported';
        }

        const permission = await Notification.requestPermission();

        if (permission === 'granted') {
            localStorage.removeItem(activeAlertsKey);
        }

        return permission;
    }

    function playSound() {
        const AudioContext = window.AudioContext || window.webkitAudioContext;

        if (!AudioContext) {
            return;
        }

        const context = window.posFoodlabStockAlertAudioContext || new AudioContext();
        window.posFoodlabStockAlertAudioContext = context;

        if (context.state === 'suspended') {
            context.resume();
        }

        const oscillator = context.createOscillator();
        const volume = context.createGain();
        oscillator.type = 'sine';
        oscillator.frequency.setValueAtTime(880, context.currentTime);
        volume.gain.setValueAtTime(0.0001, context.currentTime);
        volume.gain.exponentialRampToValueAtTime(0.18, context.currentTime + 0.03);
        volume.gain.exponentialRampToValueAtTime(0.0001, context.currentTime + 0.45);
        oscillator.connect(volume);
        volume.connect(context.destination);
        oscillator.start();
        oscillator.stop(context.currentTime + 0.46);
    }

    function setSoundEnabled(enabled) {
        localStorage.setItem(soundPreferenceKey, enabled ? 'true' : 'false');

        if (enabled) {
            localStorage.removeItem(activeAlertsKey);
            playSound();
        }
    }

    function statusRank(status) {
        return status === 'habis' ? 2 : status === 'menipis' ? 1 : 0;
    }

    function handleLowStock(items) {
        const current = new Map(items.map((item) => [item.key, item]));
        let previous = [];

        try {
            previous = JSON.parse(localStorage.getItem(activeAlertsKey) || '[]');
        } catch (error) {
            console.error('Unable to read the saved low-stock alert state.', error);
            previous = [];
        }

        const priorStatuses = new Map();
        if (Array.isArray(previous)) {
            for (const key of previous) {
                priorStatuses.set(key, 'menipis');
            }
        } else if (previous && typeof previous === 'object') {
            for (const [key, status] of Object.entries(previous)) {
                if (statusRank(status) > 0) {
                    priorStatuses.set(key, status);
                }
            }
        }

        const newAlerts = [];

        for (const [key, item] of current) {
            if (statusRank(item.status) <= statusRank(priorStatuses.get(key))) {
                continue;
            }

            newAlerts.push({ key, item });
        }

        for (const { key, item } of newAlerts) {
            const title = item.status === 'habis'
                ? `Stok habis di ${item.outlet}`
                : `Stok menipis di ${item.outlet}`;
            const minimum = item.minimum === null
                ? 'Minimum belum diatur.'
                : `Minimum ${item.minimum} ${item.unit}.`;
            const body = `${item.ingredient}: ${item.stock} ${item.unit}. ${minimum}`;

            if (permissionState() === 'granted') {
                new Notification(title, { body, tag: `stock-${key}` });
            }
        }

        if (newAlerts.length > 0 && soundEnabled()) {
            playSound();
        }

        localStorage.setItem(
            activeAlertsKey,
            JSON.stringify(Object.fromEntries([...current].map(([key, item]) => [key, item.status])))
        );
    }

    window.posFoodlabStockAlerts = {
        handleLowStock,
        permissionState,
        playSound,
        requestPermission,
        setSoundEnabled,
        soundEnabled,
    };
})();
