import { computed, reactive, ref } from 'vue';

/**
 * "Tell me when it's ready" (#6766): a browser notification and a short sound from this open
 * page. Nothing leaves the browser and nothing is stored, so closing the page forgets it.
 */

const watched = reactive(new Set<string>());
const permission = ref<string>(
    typeof Notification === 'undefined'
        ? 'unsupported'
        : Notification.permission,
);
let audio: AudioContext | null = null;

// Phone browsers either have no notifications for pages (iPhone) or only through a service
// worker (Android), where `new Notification()` throws.
const phone =
    typeof navigator !== 'undefined' &&
    /Android|iPhone|iPad|iPod/.test(navigator.userAgent);

export const canTellWhenReady = computed(
    () => !phone && ['default', 'granted'].includes(permission.value),
);

/** While someone waits for this, the checks keep their pace in a background tab. */
export const someoneWaits = computed(() => watched.size > 0);

export const isWatched = (slug: string): boolean => watched.has(slug);

export function stopWatching(slug: string): void {
    watched.delete(slug);
}

/** The browser asks for permission here, after the press, and never before. */
export async function watchUntilReady(slug: string): Promise<boolean> {
    try {
        // Made during the press, or the browser won't let it sound later.
        audio ??= new AudioContext();
        void audio.resume();
    } catch {
        audio = null; // No sound, then.
    }

    permission.value = await Notification.requestPermission();

    if (permission.value === 'granted') {
        watched.add(slug);
    }

    return permission.value === 'granted';
}

export function announce(slug: string, title: string, body: string): void {
    stopWatching(slug);

    try {
        const notice = new Notification(title, { body, tag: `mvm-${slug}` });
        notice.onclick = () => {
            window.focus();
            notice.close();
        };
    } catch {
        permission.value = 'unsupported';
    }

    chime();
}

/** Two soft notes, half a second. */
function chime(): void {
    if (audio === null) {
        return;
    }

    const now = audio.currentTime;

    for (const [index, pitch] of [660, 880].entries()) {
        const note = audio.createOscillator();
        const volume = audio.createGain();
        const from = now + index * 0.2;
        note.frequency.value = pitch;
        volume.gain.setValueAtTime(0.0001, from);
        volume.gain.exponentialRampToValueAtTime(0.2, from + 0.02);
        volume.gain.exponentialRampToValueAtTime(0.0001, from + 0.3);
        note.connect(volume).connect(audio.destination);
        note.start(from);
        note.stop(from + 0.3);
    }
}
