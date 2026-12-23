export const n = (v) => Number(v).toLocaleString();

export function errorText(error) {
    return (error && error.message) || 'Something went wrong.';
}

export const SOURCE_LABELS = { synced: 'Synced', unsynced: 'Unsynced', registered: 'Registered in code' };
