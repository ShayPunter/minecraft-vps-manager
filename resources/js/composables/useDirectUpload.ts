import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { guardUnload } from '@/composables/useLeaveGuard';

/**
 * A direct upload to the S3 bucket (#6093): the app signs one UploadPart link per part, the
 * browser PUTs the parts (three at a time) and reads each ETag, then the app completes the
 * upload. The file never goes through Cloudflare or the app.
 *
 * A dropped connection costs only the parts that were on their way (#6756): it says so, carries
 * on when the browser is online again, and gives up after GIVE_UP_MS without any progress.
 */

const PARALLEL = 3;
const GIVE_UP_MS = 10 * 60 * 1000;
// Nothing has ever reached the bucket: more likely its CORS rule than the connection.
const GIVE_UP_FIRST_MS = 3 * 60 * 1000;
// A part without any progress for this long counts as dropped: the browser can take far longer.
const STALLED_MS = 90 * 1000;
// Answers that a new try won't change, apart from an expired link.
const REFUSED_TRIES = 4;
// New links well before they expire. The visit also keeps the session (2 h) alive for `complete`.
const RENEW_MS = 30 * 60 * 1000;

const LOST = 'Connection lost, trying again. The finished parts are kept.';
const NOTHING_ARRIVED =
    "Nothing has reached the bucket yet, trying again. If the connection is fine, check the bucket's CORS rule (Admin → World storage).";

type Started =
    | { error: string }
    | { token: string; part_bytes: number; part_urls: string[] };
type Renewed = { error: string } | { part_urls: string[] };

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/** A request that got no usable answer: worth another try. */
class Dropped extends Error {}

/** The bucket or the app said no. */
class Refused extends Error {
    constructor(
        message: string,
        public readonly status: number = 0,
    ) {
        super(message);
    }
}

async function postJson(url: string, body: unknown): Promise<unknown> {
    let response: Response;

    try {
        response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: JSON.stringify(body),
        });
    } catch {
        throw new Dropped("The app couldn't be reached. Try again.");
    }

    if (response.status >= 500) {
        throw new Dropped(`The app answered ${response.status}. Try again.`);
    }

    if (!response.ok) {
        throw new Refused(
            response.status === 401 || response.status === 419
                ? 'You were signed out. Sign in again and start the upload again.'
                : `The app answered ${response.status}.`,
            response.status,
        );
    }

    return response.json();
}

export function useDirectUpload(urls: {
    start: string;
    renew: string;
    complete: string;
    abort: string;
}) {
    const uploading = ref(false);
    const sent = ref(0);
    const total = ref(0);
    const error = ref<string | null>(null);
    // Why it isn't moving right now; null while it is.
    const waiting = ref<string | null>(null);
    const startedAt = ref(0);
    const now = ref(0);

    let token: string | null = null;
    let stopped = false;
    // When the trouble began, cleared by any progress.
    let stuckSince: number | null = null;
    let anythingArrived = false;
    const requests = new Set<XMLHttpRequest>();

    const percent = computed(() =>
        total.value > 0 ? Math.floor((sent.value / total.value) * 100) : 0,
    );
    const bytesPerSecond = computed(() => {
        const seconds = (now.value - startedAt.value) / 1000;

        return seconds > 1 ? sent.value / seconds : 0;
    });

    function putPart(
        url: string,
        blob: Blob,
        onProgress: (loaded: number) => void,
    ): Promise<string> {
        return new Promise((resolve, reject) => {
            const xhr = new XMLHttpRequest();
            let lastProgress = Date.now();
            let stalled = false;
            const watch = window.setInterval(() => {
                if (Date.now() - lastProgress > STALLED_MS) {
                    stalled = true;
                    xhr.abort();
                }
            }, 5000);
            const done = () => {
                window.clearInterval(watch);
                requests.delete(xhr);
            };
            requests.add(xhr);
            xhr.open('PUT', url);
            xhr.upload.onprogress = (event) => {
                lastProgress = Date.now();
                onProgress(event.loaded);
            };
            xhr.onload = () => {
                done();
                const etag = xhr.getResponseHeader('ETag');

                if (xhr.status >= 200 && xhr.status < 300) {
                    if (etag) {
                        resolve(etag);
                    } else {
                        reject(
                            new Refused(
                                "The bucket didn't show the part's ETag: its CORS rule needs ExposeHeaders ETag (see Admin → World storage).",
                            ),
                        );
                    }
                } else if (
                    xhr.status >= 500 ||
                    xhr.status === 408 ||
                    xhr.status === 429
                ) {
                    reject(new Dropped(`The bucket answered ${xhr.status}.`));
                } else {
                    reject(
                        new Refused(
                            `The bucket answered ${xhr.status}.`,
                            xhr.status,
                        ),
                    );
                }
            };
            xhr.onerror = () => {
                done();
                reject(new Dropped('The connection dropped.'));
            };
            xhr.onabort = () => {
                done();
                reject(
                    stalled
                        ? new Dropped('The connection stalled.')
                        : new Refused('Cancelled.'),
                );
            };
            xhr.send(blob);
        });
    }

    function moving(): void {
        stuckSince = null;
        waiting.value = null;
    }

    /**
     * After a dropped request: until the next try is due, at once when the browser comes back
     * online. Throws when there has been no progress for too long.
     */
    async function waitToRetry(attempt: number): Promise<void> {
        stuckSince ??= Date.now();
        waiting.value =
            anythingArrived || !navigator.onLine ? LOST : NOTHING_ARRIVED;
        const since = Date.now();
        const delay = Math.min(1000 * 2 ** attempt, 15_000);
        let wasOffline = !navigator.onLine;

        while (!stopped) {
            const limit =
                anythingArrived || !navigator.onLine
                    ? GIVE_UP_MS
                    : GIVE_UP_FIRST_MS;

            // `stuckSince` is cleared when another part moves again meanwhile.
            if (stuckSince !== null && Date.now() - stuckSince > limit) {
                throw new Refused(
                    anythingArrived
                        ? 'The connection was gone for too long, so the upload was given up. Start it again.'
                        : "Nothing reached the bucket: check the connection, and the bucket's CORS rule (Admin → World storage).",
                );
            }

            if (navigator.onLine) {
                if (wasOffline || Date.now() - since >= delay) {
                    return;
                }
            } else {
                wasOffline = true;

                // Some VPNs make the browser say "offline" for ever.
                if (Date.now() - since >= 30_000) {
                    return;
                }
            }

            await new Promise((r) => setTimeout(r, 250));
        }
    }

    /** Runs a request to the app until it gets an answer. */
    async function insist<T>(request: () => Promise<T>): Promise<T> {
        for (let attempt = 1; ; attempt++) {
            try {
                return await request();
            } catch (e) {
                if (stopped || !(e instanceof Dropped)) {
                    throw e;
                }

                await waitToRetry(attempt);

                if (stopped) {
                    throw e;
                }
            }
        }
    }

    async function upload(file: File): Promise<void> {
        error.value = null;
        waiting.value = null;
        stopped = false;
        stuckSince = null;
        anythingArrived = false;
        sent.value = 0;
        total.value = file.size;
        startedAt.value = Date.now();
        now.value = startedAt.value;
        uploading.value = true;

        const ticker = window.setInterval(() => (now.value = Date.now()), 1000);
        // It goes on behind the app's other pages: only a reload or a closed tab stops it.
        const unguard = guardUnload(() => `${file.name} is still uploading.`);

        try {
            const started = (await postJson(urls.start, {
                name: file.name,
                size: file.size,
            })) as Started;

            if ('error' in started) {
                error.value = started.error;

                return;
            }

            token = started.token;

            if (stopped) {
                await abortUpload();

                return;
            }

            const partBytes = started.part_bytes;
            let partUrls = started.part_urls;
            const parts = partUrls.length;
            let signedAt = Date.now();
            let renewing: Promise<void> | null = null;

            // One request for all three workers.
            const renewLinks = (): Promise<void> =>
                (renewing ??= insist(
                    () => postJson(urls.renew, { token }) as Promise<Renewed>,
                )
                    .then((renewed) => {
                        if ('error' in renewed) {
                            throw new Refused(renewed.error);
                        }

                        partUrls = renewed.part_urls;
                        signedAt = Date.now();
                    })
                    .finally(() => (renewing = null)));

            const loaded: number[] = Array.from({ length: parts }, () => 0);
            const etags: Record<number, string> = {};
            let next = 0;

            const sendPart = async (index: number): Promise<void> => {
                const blob = file.slice(
                    index * partBytes,
                    Math.min((index + 1) * partBytes, file.size),
                );
                let refusals = 0;

                for (let attempt = 1; !stopped; attempt++) {
                    if (Date.now() - signedAt > RENEW_MS) {
                        await renewLinks();
                    }

                    const usedLinksFrom = signedAt;

                    try {
                        etags[index + 1] = await putPart(
                            partUrls[index],
                            blob,
                            (bytes) => {
                                // A megabyte on its way is progress; less can be a full buffer.
                                if (bytes - loaded[index] > 0 && bytes > 1e6) {
                                    moving();
                                }

                                loaded[index] = bytes;
                                sent.value = loaded.reduce((a, b) => a + b, 0);
                            },
                        );
                        loaded[index] = blob.size;
                        anythingArrived = true;
                        moving();

                        return;
                    } catch (e) {
                        loaded[index] = 0;
                        sent.value = loaded.reduce((a, b) => a + b, 0);

                        if (stopped) {
                            throw e;
                        }

                        if (e instanceof Dropped) {
                            await waitToRetry(attempt);
                        } else if (
                            e instanceof Refused &&
                            e.status >= 400 &&
                            ++refusals < REFUSED_TRIES
                        ) {
                            // 403: the link has expired (or 400, at some providers).
                            if (usedLinksFrom === signedAt) {
                                await renewLinks();
                            }

                            await new Promise((r) =>
                                setTimeout(r, 1000 * (refusals - 1)),
                            );
                        } else {
                            throw e;
                        }
                    }
                }
            };

            const worker = async (): Promise<void> => {
                while (!stopped && next < parts) {
                    await sendPart(next++);
                }
            };

            await Promise.all(
                Array.from({ length: Math.min(PARALLEL, parts) }, worker),
            );

            if (stopped) {
                return;
            }

            sent.value = file.size;
            await insist(() => complete(etags));
            token = null;
        } catch (e) {
            if (!stopped) {
                error.value =
                    e instanceof Error ? e.message : 'The upload failed.';
                await abortUpload();
            }
        } finally {
            window.clearInterval(ticker);
            unguard();
            waiting.value = null;
            uploading.value = false;
        }
    }

    /** Asking twice is safe: the app remembers an upload it has finished. */
    function complete(etags: Record<number, string>): Promise<void> {
        return new Promise((resolve, reject) => {
            let dropped = false;
            router.post(
                urls.complete,
                { token, etags },
                {
                    preserveScroll: true,
                    onError: (errors) => {
                        error.value = errors.direct ?? 'The upload failed.';
                    },
                    onHttpException: (response) => {
                        // Cloudflare gives up after 100 s; the app may well have finished.
                        dropped = response.status >= 500;

                        return !dropped;
                    },
                    onNetworkError: () => {
                        dropped = true;

                        return false;
                    },
                    onFinish: () =>
                        dropped
                            ? reject(
                                  new Dropped("The app couldn't be reached."),
                              )
                            : resolve(),
                },
            );
        });
    }

    async function abortUpload(): Promise<void> {
        stopped = true;
        requests.forEach((xhr) => xhr.abort());

        if (token !== null) {
            const dropped = token;
            token = null;
            await postJson(urls.abort, { token: dropped }).catch(() => null);
        }
    }

    async function cancel(): Promise<void> {
        await abortUpload();
        error.value = 'Upload cancelled.';
    }

    return {
        upload,
        cancel,
        uploading,
        waiting,
        sent,
        total,
        percent,
        bytesPerSecond,
        error,
    };
}
