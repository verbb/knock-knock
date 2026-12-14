/**
 * Adds the administrator's own IP address to the Allow IPs field, once, with a note saying who it belongs to.
 */
export function mountAddMyIp(): void {
    document.querySelectorAll<HTMLElement>('[data-kk-add-ip]').forEach(container => {
        const ip = container.dataset.kkAddIp ?? '';
        const field = document.querySelector<HTMLTextAreaElement>(`textarea[name="${CSS.escape(container.dataset.kkTarget ?? '')}"]`);
        const button = container.querySelector<HTMLButtonElement>('[data-kk-add-ip-button]');

        if (!ip || !field || !button) {
            return;
        }

        const listed = () => field.value.split(/\r?\n/).some(line => line.replace(/#.*$/, '').trim() === ip);
        const sync = () => { button.disabled = listed(); };

        button.addEventListener('click', () => {
            if (listed()) {
                return;
            }

            field.value = field.value.replace(/\s*$/, '') + (field.value.trim() ? '\n' : '') + `${ip} # ${button.dataset.kkNote ?? ''}`.trim();
            field.dispatchEvent(new Event('input', { bubbles: true }));
            sync();
        });

        field.addEventListener('input', sync);
        sync();
    });
}
