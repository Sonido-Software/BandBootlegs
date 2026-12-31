/** Seconds as m:ss, or h:mm:ss past the hour; '' when the length isn't known. */
export const formatDuration = (seconds) => {
    if (seconds == null) return '';
    const s = Math.floor(seconds);
    const mm = Math.floor(s / 60) % 60;
    const ss = String(s % 60).padStart(2, '0');
    return s >= 3600 ? `${Math.floor(s / 3600)}:${String(mm).padStart(2, '0')}:${ss}` : `${mm}:${ss}`;
};

/** A set's total length in words: "1 hr 7 min". */
export const formatTotal = (seconds) => {
    const minutes = Math.round(seconds / 60);
    if (minutes < 1) return '';
    const hr = Math.floor(minutes / 60);
    return [hr && `${hr} hr`, (minutes % 60 || !hr) && `${minutes % 60} min`].filter(Boolean).join(' ');
};

/** A date-only string as "Sat, Dec 19, 2026"; `month: 'long'` spells the month out. */
export const formatDay = (iso, { month = 'short' } = {}) => iso
    ? new Date(`${iso}T00:00:00`).toLocaleDateString(undefined, { weekday: 'short', year: 'numeric', month, day: 'numeric' })
    : '';

export const plural = (n, one, many = `${one}s`) => `${n} ${n === 1 ? one : many}`;

/** "14 songs, 1 hr 7 min" */
export const setSummary = (songs) => [
    plural(songs.length, 'song'),
    formatTotal(songs.reduce((sum, s) => sum + (s.duration_seconds ?? 0), 0)),
].filter(Boolean).join(', ');
