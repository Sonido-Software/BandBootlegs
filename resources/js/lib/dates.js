/** A picked date as YYYY-MM-DD in the user's own timezone; null when nothing is picked. */
export const toDateString = (d) => {
    if (!d) return null;
    const date = d instanceof Date ? d : new Date(d);
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
};
