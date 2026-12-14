import '../css/cp.css';

import { mountActivity } from './activity.js';
import { mountAddMyIp } from './addMyIp.js';
import { mountSettings } from './settings.js';
import { registerPluginKit } from './pluginKit.js';

registerPluginKit();

function mount(): void {
    mountActivity();
    mountAddMyIp();
    mountSettings();
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount, { once: true });
} else {
    mount();
}
