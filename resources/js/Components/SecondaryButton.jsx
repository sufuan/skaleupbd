export default function SecondaryButton({
    type = 'button',
    className = '',
    disabled,
    children,
    ...props
}) {
    return (
        <button
            {...props}
            type={type}
            className={
                `sn-btn inline-flex items-center justify-center gap-1.5 rounded-[9px] px-4 py-2 text-[13px] font-semibold transition duration-150 ease-in-out focus:outline-none ${
                    disabled ? 'opacity-55 cursor-not-allowed' : ''
                } ` + className
            }
            disabled={disabled}
        >
            {children}
        </button>
    );
}
