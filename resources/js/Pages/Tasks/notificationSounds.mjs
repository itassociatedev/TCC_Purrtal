import {bundledSpecialSounds} from './bundledSpecialSounds.mjs';
export const soundEvents = [
    ['created', 'Task created', 'create-task.wav'],
    ['submitted', 'Work submitted', 'task-submitted.wav'],
    ['approved', 'Task approved / completed', 'accepted.wav'],
    ['denied', 'Request denied', 'denied.wav'],
    ['revision', 'Task returned', 'send_back.wav'],
    ['overdue', 'Task overdue', 'overdue.mp3'],
    ['followup', 'Follow-ups', 'follow-up.mp3'],
    ['ping', 'Pings and reminders', 'ping.wav'],
    ['handover', 'Handover updates', 'ping.wav'],
    ['started', 'Task started', 'create-task.wav'],
];
const settingsKey = 'tcc-task-sound-settings-v1';
export function readSoundSettings() {
    const defaults = {enabled:true,volume:65,events:{},specialMode:{enabled:true,testMode:false,volume:65,sounds:bundledSpecialSounds.map(row=>({...row}))}};
    try {
        const saved = JSON.parse(localStorage.getItem(settingsKey) || '{}') || {};
        const special = saved.specialMode;
        // An explicitly saved list (including an empty one) remains the user's choice.
        return {...defaults,...saved,specialMode:special ? {enabled:true,testMode:false,volume:65,...special,sounds:specialSoundList(special)} : defaults.specialMode};
    } catch { return defaults; }
}
export function saveSoundSettings(settings) {
    localStorage.setItem(settingsKey, JSON.stringify(settings));
}
export function soundEventKey(action = '') {
    if (/denied/i.test(action)) return 'denied';
    if (/revision|returned/i.test(action)) return 'revision';
    if (/overdue/i.test(action)) return 'overdue';
    if (/follow[ -]?up/i.test(action)) return 'followup';
    if (/ping|reminder|acknowledg/i.test(action)) return 'ping';
    if (/approved|completed|accepted/i.test(action)) return 'approved';
    if (/submitted/i.test(action)) return 'submitted';
    if (/handover|turnover/i.test(action)) return 'handover';
    if (/started/i.test(action)) return 'started';
    if (/new task|task requested|task created/i.test(action)) return 'created';
    return null;
}
export function normalizeSoundLink(value = '') {
    try {
        const url = new URL(value.trim());
        if (url.protocol !== 'https:') return null;
        if (url.hostname === 'www.dropbox.com' || url.hostname === 'dropbox.com') { url.searchParams.delete('dl'); url.searchParams.set('raw', '1'); }
        return url.toString();
    } catch { return null; }
}
export function soundUrl(key, settings = readSoundSettings()) {
    const entry = settings.events?.[key] || {};
    if (!settings.enabled || entry.enabled === false) return null;
    const source = entry.source || (entry.url ? 'link' : 'default');
    if (source === 'upload') return entry.file || null;
    if (source === 'link') return normalizeSoundLink(entry.url);
    return (soundEvents.find(row => row[0] === key)?.[2] ? `/sounds/tasks/${soundEvents.find(row => row[0] === key)[2]}` : null);
}
// Preserve previously saved special sounds when moving from per-event overrides to a pool.
export function specialSoundList(special = {}) {
    if (Array.isArray(special.sounds)) return special.sounds;
    if (!special.events) return bundledSpecialSounds.map(row=>({...row}));
    const seen = new Set();
    return Object.entries(special.events || {}).flatMap(([key, entry]) => {
        const source = entry.source || (entry.url ? 'link' : 'default');
        const value = source === 'upload' ? entry.file : source === 'link' ? normalizeSoundLink(entry.url) : null;
        if (!value || seen.has(value)) return [];
        seen.add(value);
        return [{...entry, source, id: key, name: entry.fileName || key}];
    });
}
export function specialSoundUrl(entry) {
    if (entry.enabled === false) return null;
    if (entry.source === 'bundled') return bundledSpecialSounds.some(row=>row.url===entry.url) ? entry.url : null;
    return entry.source === 'upload' ? entry.file || null : entry.source === 'link' ? normalizeSoundLink(entry.url) : null;
}
// One trigger roll per audible batch, followed by an equally weighted pool selection.
export function notificationPlayback(events, settings, random = Math.random) {
    const key = events.map(event => soundEventKey(event.action)).find(key => soundUrl(key, settings));
    const normal = soundUrl(key, settings);
    if (!normal) return null;
    const special = settings.specialMode;
    const pool = special?.enabled ? specialSoundList(special).map(specialSoundUrl).filter(Boolean) : [];
    // Test mode changes only the trigger rate; pool selection and mute rules stay the same.
    const chance = special?.testMode === true ? 0.5 : 1 / 1000;
    if (pool.length && random() < chance) {
        const index = Math.min(pool.length - 1, Math.max(0, Math.floor(random() * pool.length)));
        return {url: pool[index], volume: special.volume ?? settings.volume};
    }
    return {url: normal, volume: settings.volume};
}

// Both notification lookup paths use the same defaults to avoid mismatched filenames.
export function notificationSound(action = '') {
    return soundEvents.find(([key]) => key === soundEventKey(action))?.[2] || null;
}

// Native audio playback supports remote audio without requiring fetch/CORS permission.
export function createNotificationSoundPlayer() {
    let unlocked = false, audio = null, disposed = false;
    const unlock = () => { unlocked = true; };
    const play = async events => {
        const settings = readSoundSettings();
        if (!unlocked || disposed) return;
        const playback = notificationPlayback(events, settings);
        if (!playback) return;
        audio?.pause();
        audio = new Audio(playback.url);
        audio.preload = 'auto';
        audio.volume = Math.min(1, Math.max(0, Number(playback.volume) / 100));
        try { await audio.play(); }
        catch { /* Missing audio must never block task notifications. */ }
    };
    return { unlock, play, destroy() { disposed = true; audio?.pause(); audio = null; } };
}
