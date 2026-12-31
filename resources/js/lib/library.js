const compare = {
    name: (a, b) => a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' }),
    event: (a, b) => a.event.name.localeCompare(b.event.name, undefined, { numeric: true, sensitivity: 'base' }),
    length: (a, b) => a.duration_seconds - b.duration_seconds,
};
const missing = {
    name: () => false,
    event: (t) => !t.event,
    length: (t) => t.duration_seconds == null,
};

/**
 * The Library's songs that match a search, in the order asked for. Every word
 * has to be somewhere in the song's or its event's name. Songs without the
 * sorted value (no event, no length yet) go last either way.
 */
export const findSongs = (songs, search, { by, up } = {}) => {
    const words = search.toLocaleLowerCase().split(/\s+/).filter(Boolean);
    const found = songs.filter((t) => {
        const text = `${t.name} ${t.event?.name ?? ''}`.toLocaleLowerCase();
        return words.every((w) => text.includes(w));
    });
    if (!by) return found;
    const has = found.filter((t) => !missing[by](t)).sort((a, b) => (up ? 1 : -1) * compare[by](a, b));
    return [...has, ...found.filter(missing[by])];
};
