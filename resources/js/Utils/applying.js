const show = (type, message) => window.dispatchEvent(new CustomEvent('flash-toast', { detail: { type, message } }));

/** Options for a save that runs while the user goes on: "Applying" at the bottom until the server's answer takes its place. */
export const applying = (message = 'Saving your change. You can stay on this page.') => ({
    preserveScroll: true,
    preserveState: true,
    onStart: () => show('applying', message),
    onFinish: () => show('applied'),
    onCancel: () => show('applied'), // the user opened another page meanwhile
});
