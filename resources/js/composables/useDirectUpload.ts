import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { guardUnload } from '@/composables/useLeaveGuard';

/**
 * A direct upload to the S3 bucket (#6093): the app signs one UploadPart link per part, the
 * browser PUTs the parts (three at a time, each retried a few times) and reads each ETag,
 * then the app completes the upload. The file never goes through Cloudflare or the app.
 */

const PARALLEL = 3;
const TRIES = 4;

type Started =
    | { error: string }
    | { token: string; part_bytes: number; part_urls: string[] };

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

async function postJson(url: string, body: unknown): Promise<unknown> {
    const response = await fetch(url, {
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

    return response.json();
}

class PartError extends Error {}

export function useDirectUpload(urls: {
    start: string;
    complete: string;
    abort: string;
}) {
    const uploading = ref(false);
    const sent = ref(0);
    const total = ref(0);
    const error = ref<string | null>(null);
    const startedAt = ref(0);
    const now = ref(0);

    let token: string | null = null;
    let cancelled = false;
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
            requests.add(xhr);
            xhr.open('PUT', url);
            xhr.upload.onprogress = (event) => onProgress(event.loaded);
            xhr.onload = () => {
                requests.delete(xhr);
                const etag = xhr.getResponseHeader('ETag');

                if (xhr.status >= 200 && xhr.status < 300 && etag) {
                    resolve(etag);
                } else if (xhr.status >= 200 && xhr.status < 300) {
                    reject(
                        new PartError(
                            "The bucket didn't show the part's ETag: its CORS rule needs ExposeHeaders ETag (see Admin → World storage).",
                        ),
                    );
                } else {
                    reject(new Error(`The bucket answered ${xhr.status}.`));
                }
            };
            xhr.onerror = () => {
                requests.delete(xhr);
                reject(
                    new Error(
                        "The part didn't reach the bucket (network, or the bucket's CORS rule: see Admin → World storage).",
                    ),
                );
            };
            xhr.onabort = () => {
                requests.delete(xhr);
                reject(new Error('Cancelled.'));
            };
            xhr.send(blob);
        });
    }

    async function upload(file: File): Promise<void> {
        error.value = null;
        cancelled = false;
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
            const partBytes = started.part_bytes;
            const loaded: number[] = Array.from(
                { length: started.part_urls.length },
                () => 0,
            );
            const etags: Record<number, string> = {};
            let next = 0;

            const worker = async (): Promise<void> => {
                while (!cancelled && next < started.part_urls.length) {
                    const index = next++;
                    const blob = file.slice(
                        index * partBytes,
                        Math.min((index + 1) * partBytes, file.size),
                    );

                    for (let attempt = 1; ; attempt++) {
                        try {
                            etags[index + 1] = await putPart(
                                started.part_urls[index],
                                blob,
                                (bytes) => {
                                    loaded[index] = bytes;
                                    sent.value = loaded.reduce(
                                        (a, b) => a + b,
                                        0,
                                    );
                                },
                            );
                            loaded[index] = blob.size;
                            break;
                        } catch (e) {
                            loaded[index] = 0;

                            if (
                                cancelled ||
                                e instanceof PartError ||
                                attempt >= TRIES
                            ) {
                                throw e;
                            }

                            await new Promise((r) =>
                                setTimeout(r, 1000 * 2 ** attempt),
                            );
                        }
                    }
                }
            };

            await Promise.all(
                Array.from(
                    { length: Math.min(PARALLEL, started.part_urls.length) },
                    worker,
                ),
            );

            if (cancelled) {
                return;
            }

            sent.value = file.size;

            await new Promise<void>((resolve) => {
                router.post(
                    urls.complete,
                    { token, etags },
                    {
                        preserveScroll: true,
                        onError: (errors) => {
                            error.value = errors.direct ?? 'The upload failed.';
                        },
                        onFinish: () => resolve(),
                    },
                );
            });
            token = null;
        } catch (e) {
            if (!cancelled) {
                error.value =
                    e instanceof Error ? e.message : 'The upload failed.';
                await abortUpload();
            }
        } finally {
            window.clearInterval(ticker);
            unguard();
            uploading.value = false;
        }
    }

    async function abortUpload(): Promise<void> {
        requests.forEach((xhr) => xhr.abort());

        if (token !== null) {
            const dropped = token;
            token = null;
            await postJson(urls.abort, { token: dropped }).catch(() => null);
        }
    }

    async function cancel(): Promise<void> {
        cancelled = true;
        await abortUpload();
        error.value = 'Upload cancelled.';
    }

    return {
        upload,
        cancel,
        uploading,
        sent,
        total,
        percent,
        bytesPerSecond,
        error,
    };
}
