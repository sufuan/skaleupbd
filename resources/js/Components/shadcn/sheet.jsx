import React from 'react';
import * as DialogPrimitive from '@radix-ui/react-dialog';
import { X } from 'lucide-react';
import { cn } from '@/lib/cn';

const Sheet = DialogPrimitive.Root;
const SheetTrigger = DialogPrimitive.Trigger;
const SheetClose = DialogPrimitive.Close;
const SheetPortal = DialogPrimitive.Portal;

const SheetOverlay = React.forwardRef(({ className, ...props }, ref) => (
    <DialogPrimitive.Overlay
        ref={ref}
        className={cn(
            'fixed inset-0 z-50 bg-black/55 backdrop-blur-[2px] data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0',
            className,
        )}
        {...props}
    />
));
SheetOverlay.displayName = DialogPrimitive.Overlay.displayName;

const SheetContent = React.forwardRef(({ side = 'right', className, children, ...props }, ref) => (
    <SheetPortal>
        <div className="fin-ui-portal">
            <SheetOverlay />
            <DialogPrimitive.Content
                ref={ref}
                className={cn(
                    'fixed z-50 flex flex-col gap-4 bg-card text-card-foreground shadow-2xl border-border transition ease-in-out overflow-y-auto',
                    side === 'right' && 'inset-y-0 right-0 h-full w-full max-w-md border-l p-6',
                    side === 'bottom' && 'inset-x-0 bottom-0 max-h-[90vh] rounded-t-2xl border-t p-5',
                    className,
                )}
                {...props}
            >
                {children}
                <DialogPrimitive.Close
                    className="absolute right-4 top-4 rounded-md p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground focus:outline-none focus:ring-2 focus:ring-ring cursor-pointer"
                    aria-label="Close"
                >
                    <X className="h-4 w-4" />
                </DialogPrimitive.Close>
            </DialogPrimitive.Content>
        </div>
    </SheetPortal>
));
SheetContent.displayName = DialogPrimitive.Content.displayName;

const SheetHeader = ({ className, ...props }) => (
    <div className={cn('flex flex-col space-y-1 text-left pr-6', className)} {...props} />
);
const SheetFooter = ({ className, ...props }) => (
    <div className={cn('mt-auto flex flex-col-reverse sm:flex-row sm:justify-end gap-2 pt-3 border-t border-border', className)} {...props} />
);
const SheetTitle = React.forwardRef(({ className, ...props }, ref) => (
    <DialogPrimitive.Title ref={ref} className={cn('text-lg font-semibold text-foreground', className)} {...props} />
));
SheetTitle.displayName = DialogPrimitive.Title.displayName;

const SheetDescription = React.forwardRef(({ className, ...props }, ref) => (
    <DialogPrimitive.Description ref={ref} className={cn('text-xs text-muted-foreground', className)} {...props} />
));
SheetDescription.displayName = DialogPrimitive.Description.displayName;

export { Sheet, SheetPortal, SheetOverlay, SheetTrigger, SheetClose, SheetContent, SheetHeader, SheetFooter, SheetTitle, SheetDescription };
