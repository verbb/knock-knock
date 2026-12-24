// The parts of Craft's control panel JavaScript API this bundle uses.
export type CraftResponse = { data: { message?: string } };

declare global {
    const Craft: {
        t: (category: string, message: string, params?: Record<string, unknown>) => string;
        getActionUrl: (action: string, params?: Record<string, unknown>) => string;
        sendActionRequest: (method: string, action: string, options?: { data?: Record<string, unknown> }) => Promise<CraftResponse>;
        cp: { displaySuccess: (message?: string) => void; displayError: (message?: string) => void };
    };

    // Craft's jQuery, needed to hear changes from Selectize menus and Craft's switches, which don't fire native events
    interface Window {
        jQuery?: (element: Element | Document) => { on: (event: string, handler: () => void) => void };
    }
}

export const t = (message: string, params?: Record<string, unknown>): string => Craft.t('knock-knock', message, params);

export function errorMessage(error: unknown): string | undefined {
    return (error as { response?: { data?: { message?: string } } }).response?.data?.message;
}
