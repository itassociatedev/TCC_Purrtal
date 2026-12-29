import { useCallback, useState } from 'react';
import ConfirmModal from '@/Components/ConfirmModal';

const colors = {
    danger: 'bg-red-600 hover:bg-red-500 focus:bg-red-500 active:bg-red-700',
    normal: 'bg-indigo-600 hover:bg-indigo-500 focus:bg-indigo-500 active:bg-indigo-700',
};

/**
 * Asks in a modal instead of the browser's own pop-up: `const [confirmDialog, askConfirm] = useConfirm();`
 * Put `confirmDialog` in the page, then call askConfirm({ title, message, confirmText, cancelText, danger, onConfirm }).
 */
export default function useConfirm() {
    const [open, setOpen] = useState(false);
    const [question, setQuestion] = useState({}); // kept while the modal fades out, so its words do not change
    const ask = useCallback(next => { setQuestion(next); setOpen(true); }, []);
    const { title, message, confirmText, cancelText = 'Cancel', danger = false, onConfirm } = question;

    const dialog = (
        <ConfirmModal
            show={open}
            onClose={() => setOpen(false)}
            onConfirm={() => {
                if (!open) return; // a second click while it fades out
                setOpen(false);
                onConfirm();
            }}
            title={title}
            message={message}
            confirmText={confirmText}
            cancelText={cancelText}
            confirmColor={danger ? colors.danger : colors.normal}
        />
    );

    return [dialog, ask];
}
