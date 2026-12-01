interface HeadingSmallProps {
    title: string;
    description?: string;
    pageTitle?: boolean;
}

export default function HeadingSmall({ title, description, pageTitle = false }: HeadingSmallProps) {
    const Heading = pageTitle ? 'h1' : 'h3';
    const headingClassName = pageTitle ? 'mb-0.5 text-2xl font-bold tracking-tight text-foreground sm:text-3xl' : 'mb-0.5 text-base font-medium';

    return (
        <header className={pageTitle ? 'shared-card page-title-card px-8 py-6' : undefined}>
            <Heading className={headingClassName}>{title}</Heading>
            {description && <p className="text-muted-foreground text-sm">{description}</p>}
        </header>
    );
}
