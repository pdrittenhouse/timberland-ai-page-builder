import { Button, ButtonGroup, Notice } from '@wordpress/components';
import { useSelect, useDispatch } from '@wordpress/data';
import { useState } from '@wordpress/element';
import { STORE_NAME } from '../store';
import { watchVerificationSave } from '../utils/verificationSave';
import { insertMarkup } from '../utils/blockParser';

export default function InsertButton() {
    const [enrollment, setEnrollment] = useState(null);
    const [insertResult, setInsertResult] = useState(null);

    const markup = useSelect((select) => select(STORE_NAME).getGeneratedMarkup(), []);
    const receipt = useSelect((select) => select(STORE_NAME).getGenerationMeta()?.generation, []);
    const { clearResult } = useDispatch(STORE_NAME);

    if (!markup && !enrollment) {
        return null;
    }

    const handleInsert = (mode) => {
        const result = insertMarkup(markup, mode);
        setInsertResult(result);

        if (result.success) {
            watchVerificationSave(receipt, (error, retry) => {
                setEnrollment(error ? { error: error.message, retry } : null);
            });
            // Clear after successful insert
            setTimeout(() => {
                clearResult();
                setInsertResult(null);
            }, 2000);
        }
    };

    return (
        <div className="taipb-insert-buttons">
            {markup && <ButtonGroup>
                <Button variant="primary" onClick={() => handleInsert('append')}>
                    Append to page
                </Button>
                <Button variant="secondary" onClick={() => handleInsert('insert')}>
                    Insert at cursor
                </Button>
                <Button variant="tertiary" onClick={() => handleInsert('replace')} isDestructive>
                    Replace all
                </Button>
            </ButtonGroup>}
            {enrollment && <Notice status="error" isDismissible={false}>
                Content was saved, but verification enrollment failed: {enrollment.error}
                <Button variant="secondary" onClick={() => enrollment.retry().then(
                    () => setEnrollment(null),
                    (error) => setEnrollment((state) => ({ ...state, error: error.message }))
                )}>Retry verification enrollment</Button>
            </Notice>}

            {insertResult && (
                <Notice
                    status={insertResult.success ? 'success' : 'error'}
                    isDismissible={false}
                    className="taipb-insert-notice"
                >
                    {insertResult.success
                        ? `Inserted ${insertResult.blockCount} block(s)`
                        : insertResult.error}
                </Notice>
            )}
        </div>
    );
}
