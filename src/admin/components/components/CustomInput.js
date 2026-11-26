import { TextControl } from '@wordpress/components';

// Memoise the CustomInput to prevent unnecessary re-renders
const CustomInput = ({ 
    label, 
    description, 
    value, 
    onChange, 
    onBlur,
    error, 
    children,
    ...props 
}) => (
    <div className="mb-4">
        <div className="atria-connector-label">
            {label}
            {description && (
                <span className="atria-connector-field-description">{description}</span>
            )}
        </div>
        <div className="atria-connector-input">
            <TextControl
                label=""
                value={value}
                onChange={onChange}
                onBlur={() => onBlur && onBlur(value)}
                {...props}
            />
        </div>
        {children} 
        {error && (
            <div className="atria-connector-field-error">{error}</div>
        )}
    </div>
);

export default CustomInput;