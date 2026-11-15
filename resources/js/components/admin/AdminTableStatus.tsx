const attentionColors: Record<string, string> = {
    failed: 'bg-rose-50 text-rose-700 ring-rose-200',
    rejected: 'bg-rose-50 text-rose-700 ring-rose-200',
    urgent: 'bg-rose-50 text-rose-700 ring-rose-200',
};

export default function AdminTableStatus({ status }: { status: string }) {
    const key = status.trim().toLowerCase().replace(/ /g, '_');
    const label = status.trim().replace(/_/g, ' ');

    return <span className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2.5 py-1 text-[11px] font-medium capitalize ring-1 ring-inset ${attentionColors[key] ?? 'bg-slate-50 text-slate-700 ring-slate-200'}`}>
        <span aria-hidden="true" className="size-1.5 shrink-0 rounded-full bg-current opacity-70" />
        {label}
    </span>;
}
