import '@verbb/plugin-kit-web/plugin-kit.css';

import { PkAlert } from '@verbb/plugin-kit-web/components/alert/pk-alert.js';
import { PkBrowserFrame } from '@verbb/plugin-kit-web/components/browser-frame/pk-browser-frame.js';
import { PkButton } from '@verbb/plugin-kit-web/components/button/pk-button.js';
import { PkCopyButton } from '@verbb/plugin-kit-web/components/copy-button/pk-copy-button.js';
import { PkDataTable } from '@verbb/plugin-kit-web/components/data-table/pk-data-table.js';
import { PkDataTableToolbar } from '@verbb/plugin-kit-web/components/data-table/pk-data-table-toolbar.js';
import { PkDialog } from '@verbb/plugin-kit-web/components/dialog/pk-dialog.js';
import { PkStatePanel } from '@verbb/plugin-kit-web/components/state-panel/pk-state-panel.js';
import { PkStatusLabel } from '@verbb/plugin-kit-web/components/status-label/pk-status-label.js';

// Referencing each constructor keeps its element definition in the bundle.
const constructors = [PkAlert, PkBrowserFrame, PkButton, PkCopyButton, PkDataTable, PkDataTableToolbar, PkDialog, PkStatePanel, PkStatusLabel] as const;

export function registerPluginKit(): void {
    for (const constructor of constructors) {
        if (typeof constructor !== 'function') {
            throw new Error('Knock Knock is missing a Plugin Kit component.');
        }
    }
}
