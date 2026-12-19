export default function InputError({ message, className = '', ...props }) {
    return message ? (
        <p
            {...props}
            role="alert"
            style={{ color: 'var(--bad)' }}
            className={'text-[13px] font-medium mt-1 ' + className}
        >
            {message}
        </p>
    ) : null;
}
