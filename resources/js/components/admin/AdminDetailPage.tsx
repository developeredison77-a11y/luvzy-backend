import { Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import type { ReactNode } from 'react';

type AdminDetailPageProps = {
    backHref: string;
    backLabel: string;
    eyebrow: string;
    title: string;
    description?: string;
    leading?: ReactNode;
    actions?: ReactNode;
    className?: string;
    children: ReactNode;
};

export function AdminDetailPage({ backHref, backLabel, eyebrow, title, description, leading, actions, className = '', children }: AdminDetailPageProps) {
    return <div className={`admin-detail-page ${className}`}>
        <Link href={backHref} className="admin-detail-back-link"><ArrowLeft aria-hidden="true" className="size-4" />{backLabel}</Link>
        <header className="admin-detail-header">
            {leading && <div className="admin-detail-header__leading">{leading}</div>}
            <div className="min-w-0 flex-1">
                <p className="admin-detail-eyebrow">{eyebrow}</p>
                <h1 className="admin-detail-title">{title}</h1>
                {description && <p className="admin-detail-description">{description}</p>}
            </div>
            {actions && <div className="admin-detail-actions">{actions}</div>}
        </header>
        <div className="admin-detail-content">{children}</div>
    </div>;
}

type AdminDetailSectionProps = {
    title: string;
    description?: string;
    icon?: ReactNode;
    actions?: ReactNode;
    children: ReactNode;
    className?: string;
};

export function AdminDetailSection({ title, description, icon, actions, children, className = '' }: AdminDetailSectionProps) {
    return <section className={`admin-detail-section ${className}`}>
        <header className="admin-detail-section__header">
            <div className="flex min-w-0 items-start gap-3">
                {icon && <span className="admin-detail-section__icon">{icon}</span>}
                <div className="min-w-0"><h2 className="admin-detail-section__title">{title}</h2>{description && <p className="admin-detail-section__description">{description}</p>}</div>
            </div>
            {actions && <div className="admin-detail-section__actions">{actions}</div>}
        </header>
        <div className="admin-detail-section__body">{children}</div>
    </section>;
}

export function AdminDetailField({ label, children, className = '' }: { label: string; children: ReactNode; className?: string }) {
    return <div className={`admin-detail-field ${className}`}><dt>{label}</dt><dd>{children}</dd></div>;
}
