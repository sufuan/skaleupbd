export default function InputLabel({
    value,
    className = '',
    children,
    ...props
}) {
    return (
        <label
            {...props}
            className={
                `sn-label block text-[13px] font-semibold ` +
                className
            }
        >
            {value ? value : children}
        </label>
    );
}
