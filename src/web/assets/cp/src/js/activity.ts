import {
    dataTableLabels,
    type DataTableColumn,
    type DataTableQuery,
    type DataTableRow,
    type PkDataTable,
} from '@verbb/plugin-kit-web/components/data-table.js';

import { confirmAction } from './confirmDialog.js';
import { errorMessage, t } from './craft.js';

type ActivityConfig = {
    canManage: boolean;
    sites: { value: number; label: string }[];
    retention: string;
};

const dateFormat = new Intl.DateTimeFormat(document.documentElement.lang || undefined, { dateStyle: 'medium', timeStyle: 'short' });
const formatDate = (value: unknown): string => value ? dateFormat.format(new Date(String(value))) : '';

// How long until a lockout ends, such as "14 minutes", shown beside its end time
function timeLeft(value: unknown): string {
    const minutes = Math.ceil((new Date(String(value)).getTime() - Date.now()) / 60000);

    return minutes > 0 ? t('{count, plural, =1{# minute} other{# minutes}}', { count: minutes }) : t('less than a minute');
}

async function getJson<T>(action: string, params: Record<string, string> = {}, signal?: AbortSignal): Promise<T> {
    const url = new URL(Craft.getActionUrl(action), location.href);

    for (const [key, value] of Object.entries(params)) {
        url.searchParams.set(key, value);
    }

    const response = await fetch(url, { signal, credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });

    if (!response.ok) {
        throw new Error(`Knock Knock couldn’t load ${action}.`);
    }

    return response.json() as Promise<T>;
}

function emptyState(heading: string, message = ''): HTMLElement {
    const panel = document.createElement('pk-state-panel');
    panel.slot = 'empty';
    panel.setAttribute('size', 'sm');
    panel.setAttribute('heading-level', '3');
    panel.setAttribute('heading', heading);
    panel.textContent = message;

    return panel;
}

function createTable(label: string, columns: DataTableColumn[]): PkDataTable {
    const table = document.createElement('pk-data-table') as PkDataTable;
    table.mode = 'remote';
    table.layout = 'embedded';
    table.label = label;
    table.searchable = false;
    table.columnControls = false;
    table.columns = columns;
    table.labels = Object.fromEntries(Object.entries(dataTableLabels).map(([key, value]) => [key, t(value)])) as typeof dataTableLabels;

    return table;
}

// Shows a table's row count beside its heading once it has loaded
function showCount(table: PkDataTable, name: string): void {
    const count = document.querySelector<HTMLElement>(`[data-kk-count="${name}"]`);

    table.addEventListener('pk-load', (event: Event) => {
        const { result } = (event as CustomEvent<{ result: { total?: number; rows: DataTableRow[] } }>).detail;
        const total = result.total ?? result.rows.length;

        if (count) {
            count.textContent = String(total);
            count.hidden = false;
            count.classList.toggle('kk-count--bad', name === 'lockouts' && total > 0);
        }
    });
}

async function runAction(action: string, data: Record<string, unknown>, tables: PkDataTable[]): Promise<void> {
    try {
        const response = await Craft.sendActionRequest('POST', action, { data });
        Craft.cp.displaySuccess(response.data.message);
    } catch (error) {
        Craft.cp.displayError(errorMessage(error));
    }

    // The server decides what happened, including when a row was already out of date
    await Promise.all(tables.map(table => table.refresh()));
}

export function mountActivity(): void {
    const lockoutsContainer = document.querySelector<HTMLElement>('[data-kk-lockouts]');
    const attemptsContainer = document.querySelector<HTMLElement>('[data-kk-attempts]');

    if (!lockoutsContainer || !attemptsContainer) {
        return;
    }

    const config = JSON.parse(attemptsContainer.dataset.kkAttempts ?? '{}') as ActivityConfig;

    const lockouts = createTable(t('Lockouts'), [
        { id: 'network', label: t('IP Address'), hideable: false, wrap: false },
        { id: 'attempts', label: t('Attempts'), type: 'number' },
        { id: 'lastAttempt', label: t('Last Attempt'), wrap: false, renderCell: ({ value }) => formatDate(value) },
        { id: 'lockedUntil', label: t('Locked Until'), wrap: false, renderCell: ({ value }) => `${formatDate(value)} (${timeLeft(value)})` },
    ]);
    lockouts.rowKey = 'network';
    lockouts.hideToolbar = true;
    lockouts.hideFooter = true;
    lockouts.append(emptyState(t('No IP addresses are locked out.')));
    lockouts.dataSource = async (_query, { signal }) => {
        const result = await getJson<{ lockouts: DataTableRow[] }>('knock-knock/activity/lockouts', {}, signal);

        return { rows: result.lockouts, total: result.lockouts.length };
    };
    showCount(lockouts, 'lockouts');

    const attempts = createTable(t('Failed Attempts'), [
        { id: 'dateCreated', label: t('Date'), wrap: false, renderCell: ({ value }) => formatDate(value) },
        { id: 'ipAddress', label: t('IP Address'), hideable: false, wrap: false },
        ...(config.sites.length ? [{ id: 'site', label: Craft.t('app', 'Site') }] : []),
        { id: 'path', label: t('Path') },
    ]);
    attempts.id = 'kk-attempts-table';
    attempts.searchable = true;
    attempts.labels = { ...attempts.labels, search: t('Search IPs and paths') };

    const empty = emptyState(t('No failed attempts'), t('Failed password attempts from the last {duration} show here.', { duration: config.retention }));
    attempts.append(empty);

    // A site menu beside the search, on multi-site installs
    let siteId = '';

    if (config.sites.length) {
        const wrapper = document.createElement('div');
        wrapper.className = 'select';
        wrapper.slot = 'toolbar-controls';
        const select = document.createElement('select');
        select.setAttribute('aria-label', Craft.t('app', 'Site'));
        select.append(new Option(t('All sites'), ''), ...config.sites.map(site => new Option(site.label, String(site.value))));
        select.addEventListener('change', () => {
            siteId = select.value;
            attempts.setQuery({ pageIndex: 0 });
        });
        wrapper.append(select);
        // With the toolbar shown in the pane's heading, its slotted controls go there too
        (document.querySelector('pk-data-table-toolbar[for="kk-attempts-table"]') ?? attempts).append(wrapper);
    }

    attempts.dataSource = async (query, { signal }) => {
        const filtered = Boolean(query.search?.trim() || siteId);
        empty.setAttribute('heading', filtered ? t('No attempts match your search.') : t('No failed attempts'));
        empty.textContent = filtered ? '' : t('Failed password attempts from the last {duration} show here.', { duration: config.retention });

        const result = await getJson<{ total: number; attempts: DataTableRow[] }>('knock-knock/activity/attempts', {
            limit: String(query.pageSize),
            offset: String(query.pageIndex * query.pageSize),
            search: query.search ?? '',
            siteId,
        }, signal);

        return { rows: result.attempts, total: result.total };
    };
    showCount(attempts, 'attempts');

    // Unblocking an address can remove the page being shown, so step back to the last one there is
    attempts.addEventListener('pk-load', (event: Event) => {
        const { result, query } = (event as CustomEvent<{ result: { total?: number; rows: DataTableRow[] }; query: DataTableQuery }>).detail;

        if (!result.rows.length && result.total && query.pageIndex > 0) {
            attempts.setQuery({ pageIndex: Math.ceil(result.total / query.pageSize) - 1 });
        }
    });

    if (config.canManage) {
        lockouts.rowLabel = 'network';
        lockouts.rowActions = () => [{ id: 'unblock', label: t('Unblock'), display: 'inline' }];
        lockouts.addEventListener('pk-row-action', async (event: Event) => {
            const { row } = (event as CustomEvent<{ action: string; row: DataTableRow }>).detail;
            const confirmed = await confirmAction({
                title: t('Unblock {network}?', { network: row.network }),
                message: t('Are you sure you want to unblock {network}? Its failed attempts will be removed.', { network: row.network }),
                confirmLabel: t('Unblock'),
                cancelLabel: t('Cancel'),
            });

            if (confirmed) {
                await runAction('knock-knock/activity/unblock', { network: row.network }, [lockouts, attempts]);
            }
        });

        document.querySelector<HTMLButtonElement>('[data-kk-clear-activity]')?.addEventListener('click', async () => {
            const confirmed = await confirmAction({
                title: t('Clear all activity?'),
                message: t('Are you sure you want to remove every failed attempt? This ends all lockouts and can’t be undone.'),
                confirmLabel: t('Clear activity'),
                cancelLabel: t('Cancel'),
            });

            if (confirmed) {
                await runAction('knock-knock/activity/clear', {}, [lockouts, attempts]);
            }
        });
    }

    lockoutsContainer.append(lockouts);
    attemptsContainer.append(attempts);
}
