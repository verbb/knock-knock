/**
 * Settings page behaviour: fields that depend on a choice, the automation key buttons, and the live login page
 * preview on the Appearance page. Inputs are matched by the end of their name, so the same code works for All
 * Sites (`settings[loginHeading]`) and a single site (`settings[siteSettings][de][loginHeading]`).
 */

import { t } from './craft.js';

const byName = (suffix: string): HTMLInputElement[] =>
    Array.from(document.querySelectorAll<HTMLInputElement>(`[name$="[${CSS.escape(suffix)}]"]`));

const checkedValue = (suffix: string): string | null =>
    byName(suffix).find(input => input.type === 'radio' && input.checked)?.value ?? null;

function onChange(suffix: string, handler: () => void): void {
    byName(suffix).forEach(input => input.addEventListener('change', handler));
}

function setHidden(selector: string, hidden: boolean): void {
    document.querySelectorAll<HTMLElement>(selector).forEach(element => { element.hidden = hidden; });
}

function mountDependentFields(): void {
    const scope = () => {
        const value = checkedValue('urlScope') ?? 'except';
        setHidden('[data-kk-scope-only]', value !== 'only');

        document.querySelectorAll<HTMLElement>('[data-kk-scope]').forEach(list => {
            list.dataset.kkScope = value;

            // Unprotected URLs are the whole list for "the whole site", so they can't be folded away there. Under
            // "only some URLs" they start folded away unless there are some.
            const except = list.querySelector<HTMLDetailsElement>('[data-kk-except]');

            if (except) {
                except.open = value !== 'only' || Boolean(except.querySelector('textarea')?.value.trim());
            }
        });
    };
    const staticCaching = () => {
        const select = document.querySelector<HTMLSelectElement>('select[name$="[enableStaticCaching]"]');

        if (select) {
            setHidden('[data-kk-static-only]', select.value === '' || select.value === '0');
        }
    };
    // The boolean menu is a Selectize menu, which reports changes through jQuery only
    document.querySelectorAll('select[name$="[enableStaticCaching]"]').forEach(select => {
        select.addEventListener('change', staticCaching);
        window.jQuery?.(select).on('change', staticCaching);
    });
    const cp = () => setHidden('[data-kk-cp-ip-note]', checkedValue('cpProtectionMode') !== 'allowedIpsOnly');
    const loginPage = () => {
        const mode = checkedValue('loginPageMode');

        if (mode === null) {
            return;
        }

        setHidden('[data-kk-login-custom]', mode !== 'custom');
        setHidden('[data-kk-login-default]', mode !== 'default');
    };

    onChange('urlScope', scope);
    onChange('cpProtectionMode', cp);
    onChange('loginPageMode', loginPage);

    document.querySelectorAll<HTMLSelectElement>('[data-kk-duration-preset]').forEach(select => {
        const custom = select.closest('.input')?.querySelector<HTMLElement>('[data-kk-duration-custom]')
            ?? document.querySelector<HTMLElement>('[data-kk-duration-custom]');
        const sync = () => {
            if (custom) {
                custom.hidden = select.value !== 'custom';
            }
        };

        select.addEventListener('change', sync);
        sync();
    });
}

function mountAutomationKey(): void {
    document.querySelectorAll<HTMLElement>('[data-kk-automation-key]').forEach(container => {
        const input = container.querySelector<HTMLInputElement>('input[name$="[automationKey]"]');

        if (!input) {
            return;
        }

        const notice = (message: string) => Craft.cp.displaySuccess(message);
        const sync = () => { container.dataset.kkHasKey = input.value.trim() ? 'true' : 'false'; };
        const set = (value: string) => {
            input.value = value;
            input.dispatchEvent(new Event('input', { bubbles: true }));
            sync();
        };

        input.addEventListener('input', sync);
        input.addEventListener('change', sync);

        container.querySelector('[data-kk-key-generate]')?.addEventListener('click', () => {
            const bytes = crypto.getRandomValues(new Uint8Array(32));
            set(Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join(''));
            notice(t('Key generated. Save to start using it.'));
        });

        container.querySelector('[data-kk-key-copy]')?.addEventListener('click', async () => {
            if (!input.value) {
                return;
            }

            // Browsers leave out the clipboard API on pages that aren't secure, such as a control panel over HTTP
            if (navigator.clipboard) {
                await navigator.clipboard.writeText(input.value);
            } else {
                // Text in a disabled field can't be selected, such as a key from the config file
                const { disabled } = input;
                input.disabled = false;
                input.select();
                const copied = document.execCommand('copy');
                input.disabled = disabled;

                if (!copied) {
                    Craft.cp.displayError(t('Couldn’t copy the key.'));

                    return;
                }
            }

            notice(Craft.t('app', 'Copied to clipboard.'));
        });

        container.querySelector('[data-kk-key-clear]')?.addEventListener('click', () => set(''));
    });
}

function mountPreview(): void {
    const frame = document.querySelector<HTMLElement>('[data-kk-preview-frame]');

    if (!frame) {
        return;
    }

    const base = frame.dataset.kkPreviewFrame ?? frame.getAttribute('src') ?? '';
    let timer: number | undefined;

    const refresh = () => {
        const url = new URL(base, window.location.href);
        const params: Record<string, string | null> = {
            heading: byName('loginHeading').find(input => !input.disabled)?.value ?? null,
            message: (document.querySelector<HTMLTextAreaElement>('textarea[name$="[loginMessage]"]:not([disabled])')?.value) ?? null,
            buttonColor: byName('loginButtonColor')[0]?.value ?? null,
            backgroundColor: byName('loginBackgroundColor')[0]?.value ?? null,
            pattern: checkedValue('loginBackgroundPattern'),
        };

        // A lightswitch's value lives in a hidden input beside it
        const logo = byName('showLogo').find(input => input.type === 'hidden' && !input.disabled);

        if (logo) {
            params.showLogo = logo.value ? '1' : '';
        }

        Object.entries(params).forEach(([key, value]) => {
            if (value !== null) {
                url.searchParams.set(key, value);
            }
        });

        // Plugin Kit's browser frame reloads its page when `src` changes
        frame.setAttribute('src', url.toString());
    };

    const schedule = () => {
        window.clearTimeout(timer);
        timer = window.setTimeout(refresh, 300);
    };

    const form = frame.closest('form') ?? document;
    form.addEventListener('input', schedule);
    form.addEventListener('change', schedule);
    // Craft's switches report changes through jQuery only
    window.jQuery?.(form).on('change', schedule);

    // After a refused save, the fields hold values that aren't saved
    if (frame.hasAttribute('data-kk-preview-unsaved')) {
        refresh();
    }
}

export function mountSettings(): void {
    mountDependentFields();
    mountAutomationKey();
    mountPreview();
}
