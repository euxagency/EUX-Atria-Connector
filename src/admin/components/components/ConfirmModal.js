import { __ } from '@wordpress/i18n';
import { Button, Modal } from '@wordpress/components';

/**
 * Confirm popup used before anything that syncs (bulk sync, retries) or can't be undone.
 *
 * @param {Object}   props
 * @param {string}   props.title         Question, e.g. "Run bulk sync?".
 * @param {string}   props.message       What will happen.
 * @param {string}   props.billingNote   Shown in bold: e.g. that synced events count towards billing. Optional.
 * @param {Array}    props.summary       Rows for the summary box: [{ label, value }]. Optional.
 * @param {string}   props.confirmLabel  Confirm button text, e.g. "Yes, sync now".
 * @param {boolean}  props.destructive   Red confirm button, for removing things.
 * @param {Function} props.onConfirm     Called on confirm (the popup closes first).
 * @param {Function} props.onCancel      Called on cancel, the close button, Esc or clicking outside.
 */
const ConfirmModal = ({ title, message, billingNote = '', summary = [], confirmLabel, destructive = false, onConfirm, onCancel }) => (
    <Modal title={title} className="atria-connector-confirm" size="medium" onRequestClose={onCancel}>
        {message && <p>{message}</p>}
        {billingNote && (
            <p>
                <strong>{billingNote}</strong>
            </p>
        )}
        {summary.length > 0 && (
            <ul className="atria-connector-confirm-summary">
                {summary.map(({ label, value }) => (
                    <li key={label}>
                        <span>{label}</span>
                        {value}
                    </li>
                ))}
            </ul>
        )}
        <div className="atria-connector-confirm-actions">
            <Button variant="tertiary" onClick={onCancel}>
                {__('Cancel', 'atria-connector')}
            </Button>
            <Button
                variant="primary"
                isDestructive={destructive}
                onClick={() => {
                    onCancel();
                    onConfirm();
                }}
            >
                {confirmLabel}
            </Button>
        </div>
    </Modal>
);

export default ConfirmModal;
