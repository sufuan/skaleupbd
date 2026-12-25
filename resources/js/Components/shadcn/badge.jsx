import React from 'react';
import { cva } from 'class-variance-authority';
import { cn } from '@/lib/cn';

const badgeVariants = cva(
    'inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 text-[11px] font-medium transition-colors whitespace-nowrap',
    {
        variants: {
            variant: {
                default: 'border-transparent bg-primary text-primary-foreground',
                secondary: 'border-transparent bg-secondary text-secondary-foreground',
                outline: 'border-border bg-card text-foreground',
                muted: 'border-transparent bg-muted text-muted-foreground',
                destructive: 'border-destructive/25 bg-destructive/10 text-destructive',
                success: 'border-transparent fin-ok-bg',
                warning: 'border-transparent fin-warn-bg',
            },
        },
        defaultVariants: {
            variant: 'secondary',
        },
    },
);

function Badge({ className, variant, ...props }) {
    return <span className={cn(badgeVariants({ variant }), className)} {...props} />;
}

export { Badge, badgeVariants };
