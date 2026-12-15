// Alert tones made with the Web Audio API (no audio files). Keys match App\Support\PushSettings::SOUNDS.
// Browsers only allow sound after the user has touched the page once, so the context is unlocked on the first gesture.
let ctx = null;

function context() {
    if (typeof window === 'undefined') return null;
    const AC = window.AudioContext || window.webkitAudioContext;
    if (!AC) return null;
    ctx ??= new AC();
    if (ctx.state === 'suspended') ctx.resume().catch(() => {});
    return ctx;
}

if (typeof document !== 'undefined') {
    const unlock = () => { context(); document.removeEventListener('pointerdown', unlock); document.removeEventListener('keydown', unlock); };
    document.addEventListener('pointerdown', unlock);
    document.addEventListener('keydown', unlock);
}

/** One note: frequency, start offset, length (seconds), wave shape, volume. */
function tone(ac, freq, at, len, type = 'sine', vol = 0.25, endFreq = null) {
    const o = ac.createOscillator();
    const g = ac.createGain();
    const t0 = ac.currentTime + at;
    o.type = type;
    o.frequency.setValueAtTime(freq, t0);
    if (endFreq) o.frequency.linearRampToValueAtTime(endFreq, t0 + len);
    g.gain.setValueAtTime(0.0001, t0);
    g.gain.exponentialRampToValueAtTime(vol, t0 + 0.02);
    g.gain.exponentialRampToValueAtTime(0.0001, t0 + len);
    o.connect(g).connect(ac.destination);
    o.start(t0);
    o.stop(t0 + len + 0.05);
}

const SOUNDS = {
    chime: (ac) => { tone(ac, 880, 0, 0.5); tone(ac, 1318, 0.12, 0.6); },
    beep: (ac) => { tone(ac, 1000, 0, 0.14, 'square', 0.12); tone(ac, 1000, 0.22, 0.14, 'square', 0.12); },
    alarm: (ac) => { for (let i = 0; i < 4; i++) tone(ac, i % 2 ? 660 : 880, i * 0.22, 0.2, 'square', 0.14); },
};

// Uploaded sounds (Settings > Notifications): id -> audio URL. Set from the shared page props (AppLayout) and by the settings page.
let files = {};
const players = {};
const MAX_FILE_SECONDS = 5;

export function setSoundLibrary(map) {
    files = map && typeof map === 'object' ? map : {};
}

function playFile(url) {
    const a = (players[url] ??= new Audio(url));
    a.volume = 0.8;
    a.currentTime = 0;
    a.play().catch(() => { /* audio blocked */ });
    setTimeout(() => a.pause(), MAX_FILE_SECONDS * 1000); // alerts are short: never let a long clip run on
}

/** Play a tone by key (built-in tone or uploaded file). 'none', unknown keys and blocked audio are silent (never throws). */
export function playSound(key) {
    try {
        if (files[key]) return playFile(files[key]);
        const play = SOUNDS[key];
        if (!play) return;
        const ac = context();
        if (ac) play(ac);
    } catch { /* audio blocked: nothing to do */ }
}

export const previewSound = playSound;
