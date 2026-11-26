// Grey pulsing placeholder while data loads. Size it with classes (e.g. h-[120px]) or style.
const Skeleton = ({ className = '', style }) => (
    <div className={`atria-connector-skeleton ${className}`} style={style} aria-hidden="true" />
);

export default Skeleton;
