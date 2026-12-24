// Ids of this browser's background imports and downloads; the server keeps their progress.
const KEY = 'assetTasks';

export const trackedTasks = () => {
    try {
        return JSON.parse(localStorage.getItem(KEY)) || [];
    } catch {
        return [];
    }
};

const save = ids => {
    localStorage.setItem(KEY, JSON.stringify(ids));
    window.dispatchEvent(new Event('asset-tasks'));
};

export const newTaskId = () => Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
// Trying an approval again replaces its old message: approval12x… is request 12.
const requestOf = id => id.match(/^approval\d+x/)?.[0] ?? id;
export const trackTask = id => save([...trackedTasks().filter(other => requestOf(other) !== requestOf(id)), id]);
export const forgetTask = id => save(trackedTasks().filter(other => other !== id));
