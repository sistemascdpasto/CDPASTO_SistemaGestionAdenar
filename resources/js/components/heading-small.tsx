import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';

interface HeadingSmallProps {
    title: string;
    description?: string;
    pageTitle?: boolean;
    icon?: LucideIcon;
    titleAside?: ReactNode;
    underTitle?: ReactNode;
    topRight?: ReactNode;
    footerRight?: ReactNode;
}

export default function HeadingSmall({
    title,
    description,
    pageTitle = false,
    icon: Icon,
    titleAside,
    underTitle,
    topRight,
    footerRight,
}: HeadingSmallProps) {
    const Heading = pageTitle ? 'h1' : 'h3';
    const headingClassName = pageTitle ? 'mb-0.5 text-2xl font-bold tracking-tight text-foreground sm:text-3xl' : 'mb-0.5 text-base font-medium';

    if (pageTitle && Icon) {
        return (
            <header className="shared-card page-title-card px-8 py-6">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div className="flex min-w-0 items-center gap-3">
                        <div className="brand-green-gradient flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl shadow-sm sm:h-16 sm:w-16">
                            <Icon className="size-7 text-white" />
                        </div>
                        <div className="min-w-0">
                            <div className="flex flex-wrap items-center gap-2">
                                <Heading className={headingClassName}>{title}</Heading>
                                {titleAside}
                            </div>
                            {underTitle}
                            {description && <p className="mt-0.5 text-sm text-muted-foreground">{description}</p>}
                        </div>
                    </div>
                    {topRight && <div className="shrink-0 sm:pt-1">{topRight}</div>}
                </div>
                {footerRight && (
                    <div className="mt-4 flex justify-end border-t border-border/50 pt-3">
                        {footerRight}
                    </div>
                )}
            </header>
        );
    }

    return (
        <header className={pageTitle ? 'shared-card page-title-card px-8 py-6' : undefined}>
            <Heading className={headingClassName}>{title}</Heading>
            {description && <p className="text-muted-foreground text-sm">{description}</p>}
        </header>
    );
}
