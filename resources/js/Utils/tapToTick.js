/** True when a click on a row or card is meant for the row itself: not for a button, link or field in it, and not the end of marking text to copy. */
export default function isRowTap(event) {
    if (event.target.closest('a, button, input, label, select, textarea')) return false;
    if (event.shiftKey) return true;
    const marked = window.getSelection();
    return !(marked && !marked.isCollapsed && event.currentTarget.contains(marked.anchorNode));
}
