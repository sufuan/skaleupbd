import React from 'react';
import { cva } from 'class-variance-authority';
import { cn } from '@/lib/cn';

const alertVariants = cva(
    'relative w-full rounded-xl border px-4 py-3 text-sm flex items-start gap-3',
    {
        variants: {
            variant: {
                default: 'border-border bg-card text-foreground',
                info: 'border-primary/20 bg-secondary/70 text-foreground',
                destructive: 'border-destructive/30 bg-destructive/10 text-destructive',
                warning: 'border-amber-500/30 fin-warn-bg',
                success: 'border-emerald-500/30 fin-ok-bg',
            },
        },
        defaultVariants: {
            variant: 'default',
        },
    },
);

const Alert = React.forwardRef(({ className, variant, ...props }, ref) => (
    <div ref={ref} role="alert" className={cn(alertVariants({ variant }), className)} {...props} />
));
Alert.displayName = 'Alert';

const AlertTitle = React.forwardRef(({ className, ...props }, ref) => (
    <h5 ref={ref} className={cn('font-semibold leading-snug tracking-tight', className)} {...props} />
));
AlertTitle.displayName = 'AlertTitle';

const AlertDescription = React.forwardRef(({ className, ...props }, ref) => (
    <div ref={ref} className={cn('text-xs leading-relaxed opacity-90', className)} {...props} />
));
AlertDescription.displayName = 'AlertDescription';

export { Alert, AlertTitle, AlertDescription };
