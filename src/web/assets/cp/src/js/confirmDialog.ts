import type { PkButton } from '@verbb/plugin-kit-web/components/button/pk-button.js';
import type { PkDialog } from '@verbb/plugin-kit-web/components/dialog/pk-dialog.js';

type ConfirmOptions = {
    title: string;
    message: string;
    confirmLabel: string;
    cancelLabel: string;
};

/**
 * Asks for confirmation in a Plugin Kit dialog, resolving `false` however the dialog is dismissed. The dialog is
 * removed afterwards, so repeated actions never leave hidden dialogs in the page.
 */
export function confirmAction(options: ConfirmOptions): Promise<boolean> {
    const dialog = document.createElement('pk-dialog') as PkDialog;
    dialog.label = options.title;

    const message = document.createElement('p');
    message.textContent = options.message;

    const cancel = document.createElement('pk-button') as PkButton;
    cancel.slot = 'footer';
    cancel.textContent = options.cancelLabel;

    const confirm = document.createElement('pk-button') as PkButton;
    confirm.slot = 'footer';
    confirm.variant = 'primary';
    confirm.textContent = options.confirmLabel;

    dialog.append(message, cancel, confirm);
    document.body.append(dialog);

    return new Promise(resolve => {
        let confirmed = false;

        cancel.addEventListener('click', () => void dialog.hide('api'));
        confirm.addEventListener('click', () => {
            confirmed = true;
            void dialog.hide('api');
        });
        dialog.addEventListener('pk-after-hide', () => {
            dialog.remove();
            resolve(confirmed);
        }, { once: true });

        // The dialog renders its panel asynchronously, so wait for it before opening
        void dialog.updateComplete.then(() => dialog.show());
    });
}
