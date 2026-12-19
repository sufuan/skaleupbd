export default function Checkbox({ className = '', ...props }) {
    return (
        <input
            {...props}
            type="checkbox"
            style={{ accentColor: 'var(--sn-acc)' }}
            className={
                'h-4 w-4 rounded border-[var(--field-line)] bg-[var(--field-bg)] text-[#411550] shadow-none focus:ring-[#411550] ' +
                className
            }
        />
    );
}
