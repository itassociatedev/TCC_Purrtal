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
export const trackTask = id => save([...trackedTasks().filter(other => other !== id), id]);
export const forgetTask = id => save(trackedTasks().filter(other => other !== id));
