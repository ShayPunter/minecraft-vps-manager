import AxeBuilder from '@axe-core/playwright';
import type { Page } from '@playwright/test';
import type { ServerSummary } from '../../resources/js/types/servers';
import { expect } from './fixtures';

/** A server card's data, stopped unless told otherwise. */
export function server(values: Partial<ServerSummary> = {}): ServerSummary {
    return {
        id: 9001,
        name: 'Friday Survival',
        slug: 'friday-survival',
        description: 'Our weekly world',
        icon_url: null,
        visibility: 'public',
        game: {
            label: 'Java Edition · Paper 26.2',
            version: '26.2',
            kind: 'paper',
            pack: null,
        },
        whitelist: null,
        status: 'stopped',
        status_label: 'Stopped',
        look: 'off',
        progress: null,
        last_stop: null,
        health: null,
        can_view_log: false,
        address: null,
        ip_address: null,
        dns_error: null,
        location_note: null,
        players_online: null,
        idle_minutes: 15,
        stops_at: null,
        stops_in_seconds: null,
        max_uptime_ends_at: null,
        typical_boot_seconds: null,
        boot_elapsed_seconds: null,
        installs_pack: false,
        start_failed: false,
        error: null,
        error_label: null,
        can_start: true,
        start_blocked: null,
        can_stop: false,
        can_force_delete: false,
        ...values,
    };
}

/**
 * Opens a page as if the database held these servers. Real ones would show up in every
 * other spec's lists (accounts.spec expects none).
 */
export async function openWithServers(
    page: Page,
    path: string,
    servers: ServerSummary[],
): Promise<void> {
    await page.route(
        (url) => url.pathname === path,
        async (route) => {
            const response = await route.fetch();
            const body = (await response.text()).replace(
                /(<script data-page="app" type="application\/json">)(.*?)(<\/script>)/s,
                (_, open: string, json: string, close: string) => {
                    const data = JSON.parse(json);
                    data.props.servers = servers;

                    return (
                        open +
                        JSON.stringify(data).replaceAll('<', '\\u003c') +
                        close
                    );
                },
            );
            await route.fulfill({ response, body });
        },
        { times: 1 },
    );
    await page.goto(path);
    await expect(
        page.locator(`[data-test="server-${servers[0].slug}"]`),
    ).toBeVisible();
}

/** Every control has a name, every page one h1 and one main (#6758, #6767). */
const NAMES_AND_STRUCTURE = [
    'aria-input-field-name',
    'aria-toggle-field-name',
    'button-name',
    'duplicate-id-aria',
    'heading-order',
    'image-alt',
    'input-button-name',
    'label',
    'label-content-name-mismatch',
    'landmark-main-is-top-level',
    'landmark-one-main',
    'link-name',
    'page-has-heading-one',
    'select-name',
];

/** What axe finds for these rules, short enough to read in a failure. */
export async function axe(
    page: Page,
    rules: string[] = NAMES_AND_STRUCTURE,
): Promise<string[]> {
    // Colours fade in after a theme change or a hover: measure them once they are there.
    await page.evaluate(() =>
        Promise.all(
            document
                .getAnimations()
                // Not a blinking caret, which never ends.
                .filter((a) => a.effect?.getTiming().iterations !== Infinity)
                .map((a) => a.finished),
        ).catch(() => {}),
    );
    const { violations } = await new AxeBuilder({ page })
        .withRules(rules)
        .analyze();

    return violations.flatMap((violation) =>
        violation.nodes.map(
            (node) =>
                `${violation.id}: ${node.target.join(' ')} ${node.any[0]?.message ?? ''}`,
        ),
    );
}
