import { select, subscribe } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';

export function acknowledgeVerificationSave(postId, receipt) {
    return apiFetch({ path: '/taipb/v1/generation/applied', method: 'POST',
        data: { post_id: postId, receipt: receipt.id },
    }).then(() => { window.dispatchEvent(new Event('taipb-verification-enrolled')); });
}

// Observe an actual successful save, never insertion alone. Also covers new posts whose
// server ID did not exist at generation time. The server independently matches saved blocks.
export function watchVerificationSave(receipt, onResult = () => {}) {
    if (!receipt?.id) return () => {};
    let saving = false;
    const unsubscribe = subscribe(() => {
        const editor = select('core/editor');
        if (!editor) return;
        if (editor.isSavingPost() && !editor.isAutosavingPost()) saving = true;
        if (!saving || editor.isSavingPost() || editor.isEditedPostDirty() || !editor.didPostSaveRequestSucceed()) return;
        unsubscribe();
        const postId = editor.getCurrentPostId();
        if (!postId) { onResult(new Error('Saved post ID is unavailable.')); return; }
        const retry = () => acknowledgeVerificationSave(postId, receipt);
        retry().then(() => onResult(null), (error) => onResult(error, retry));
    });
    return unsubscribe;
}
