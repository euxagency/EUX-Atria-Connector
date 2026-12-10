import { Tooltip } from '@wordpress/components';

/**
 * A small "i" after a field label that shows help text on hover or focus.
 *
 * @param {Object} props
 * @param {string} props.text The help text. Nothing is shown without it.
 */
const FieldTooltip = ({ text }) => {
    if (!text) {
        return null;
    }

    return (
        <Tooltip text={text} delay={300}>
            <span className="atria-connector-field-tooltip" aria-label={text} tabIndex={0}>
                i
            </span>
        </Tooltip>
    );
};

export default FieldTooltip;
