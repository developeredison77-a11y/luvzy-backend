import AdminLayout from '@/components/admin/AdminLayout';
import AdminTablePagination from '@/components/admin/AdminTablePagination';
import CampaignDialog from '@/components/admin/notifications/CampaignDialog';
import CampaignHistory from '@/components/admin/notifications/CampaignHistory';
import NotificationPreview from '@/components/admin/notifications/NotificationPreview';
import TemplateDialog from '@/components/admin/notifications/TemplateDialog';
import { Badge, inputClass, Modal, number, primaryButton, ReasonDialog, secondaryButton, titleCase, Toggle, type CampaignRow, type TemplateOptions, type TemplateRow } from '@/components/admin/notifications/shared';
import { Head, Link, router } from '@inertiajs/react';
import { BellRing, Copy, Eye, Pencil, Plus, Search, Send, Trash2, Zap } from 'lucide-react';
import { useState, type FormEvent } from 'react';

type Props = {
    templates: { data: TemplateRow[]; from: number | null; to: number | null; total: number; per_page: number; current_page: number; last_page: number };
    filters: Record<string, string>;
    analytics: { draftTemplates: number; createdInRange: number; updatedInRange: number; eligibleRecipients: number; automaticTemplates: number };
    automaticTemplates: { id: number; key: string; title: string; enabled: boolean; category: string | null }[];
    campaignTemplates: TemplateRow[];
    campaigns: CampaignRow[];
    options: TemplateOptions;
    canManageAutomatic: boolean;
};

type RowAction = { kind: 'toggle' | 'duplicate' | 'delete'; template: TemplateRow };
type Tab = 'templates' | 'campaigns';

const SAMPLE_NAME = 'Riya';
const fill = (text: string) => text.replace(/\{name\}/g, SAMPLE_NAME);
const stamp = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium' }).format(new Date(value)) : '—';

function TemplatePreviewModal({ template, onClose }: { template: TemplateRow; onClose: () => void }) {
    const versions = [
        { caption: 'Base', title: template.title, message: template.message },
        { caption: 'As a boy', title: template.titleBoys || template.title, message: template.messageBoys || template.message },
        { caption: 'As a girl', title: template.titleGirls || template.title, message: template.messageGirls || template.message },
    ];
    return <Modal size="xwide" eyebrow="Preview · sample member Riya" title={template.title} onClose={onClose}>
        <div className="mt-5 grid gap-6 md:grid-cols-3">{versions.map((version) => <NotificationPreview key={version.caption} caption={version.caption} title={fill(version.title)} message={fill(version.message)} imageUrl={template.imageUrl} deepLink={template.deepLink} />)}</div>
        <div className="admin-dialog__actions mt-6 border-t border-slate-100 pt-4"><button type="button" onClick={onClose} className={secondaryButton}>Close</button></div>
    </Modal>;
}

export default function NotificationTemplates({ templates, filters, analytics, automaticTemplates, campaignTemplates, campaigns, options, canManageAutomatic }: Props) {
    const [tab, setTab] = useState<Tab>('templates');
    const [search, setSearch] = useState(filters.search ?? '');
    const [editing, setEditing] = useState<TemplateRow | 'new' | null>(null);
    const [sending, setSending] = useState<{ templateId: number | null } | null>(null);
    const [previewing, setPreviewing] = useState<TemplateRow | null>(null);
    const [action, setAction] = useState<RowAction | null>(null);
    const [processing, setProcessing] = useState(false);
    const [actionError, setActionError] = useState('');

    const query = (next: Record<string, string>) => {
        const merged = { search: search.trim(), category: filters.category, purpose: filters.purpose, enabled: filters.enabled, per_page: filters.per_page, ...next };
        router.get('/admin/notification-templates', Object.fromEntries(Object.entries(merged).filter(([, value]) => value)), { preserveState: true, preserveScroll: true, replace: true });
    };
    const applySearch = (event: FormEvent) => { event.preventDefault(); query({ search: search.trim() }); };
    const hasFilters = Boolean(filters.search || filters.category || filters.purpose || filters.enabled);

    const runAction = (reason: string) => {
        if (!action) return;
        const { kind, template } = action;
        const options = {
            preserveScroll: true,
            onStart: () => { setProcessing(true); setActionError(''); },
            onSuccess: () => setAction(null),
            onError: (errors: Record<string, string>) => setActionError(errors.reason ?? errors.template ?? Object.values(errors)[0] ?? 'The change could not be saved.'),
            onFinish: () => setProcessing(false),
        };
        if (kind === 'toggle') router.patch(`/admin/notification-templates/${template.id}/toggle`, { reason }, options);
        else if (kind === 'duplicate') router.post(`/admin/notification-templates/${template.id}/duplicate`, { reason }, options);
        else router.delete(`/admin/notification-templates/${template.id}`, { ...options, data: { reason } });
    };
    const startAction = (kind: RowAction['kind'], template: TemplateRow) => { setActionError(''); setAction({ kind, template }); };
    const actionText = action && ({
        toggle: { title: action.template.enabled ? `Disable “${action.template.title}”?` : `Enable “${action.template.title}”?`, description: action.template.enabled ? 'It can no longer be picked for new campaigns. Campaigns already created keep their own copy.' : 'It can be picked for new campaigns again.', label: action.template.enabled ? 'Disable' : 'Enable', tone: action.template.enabled ? 'danger' : 'primary' },
        duplicate: { title: `Duplicate “${action.template.title}”?`, description: 'The copy is created switched off. Nothing is sent.', label: 'Duplicate', tone: 'primary' },
        delete: { title: `Delete “${action.template.title}”?`, description: 'The template is removed from the list. Campaigns already sent keep their copy of the text.', label: 'Delete template', tone: 'danger' },
    } as const)[action.kind];

    return <AdminLayout><Head title="Campaigns & templates" /><div className="min-w-0 space-y-6">
        <div className="flex flex-col justify-between gap-4 sm:flex-row sm:items-end">
            <div><p className="text-sm font-medium text-[#705caa]">Customer communications</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.035em] text-[#24134b]">Campaigns &amp; templates</h1><p className="mt-2 max-w-2xl text-sm text-slate-500">Write reusable notifications and send them to a chosen audience, now or on a schedule. Each one is saved in the member's notification centre and sent as a push.</p></div>
            <div className="flex flex-wrap gap-2"><button type="button" onClick={() => setSending({ templateId: null })} className={primaryButton}><Send aria-hidden="true" className="size-4" />Send campaign</button><button type="button" onClick={() => setEditing('new')} className={secondaryButton}><Plus aria-hidden="true" className="size-4" />New template</button></div>
        </div>

        <aside aria-label="Automatic notifications" className="flex flex-col gap-3 rounded-2xl border border-violet-100 bg-violet-50/60 p-4 sm:flex-row sm:items-center">
            <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-white text-violet-700"><Zap aria-hidden="true" className="size-5" /></span>
            <div className="min-w-0 flex-1"><h2 className="text-sm font-semibold text-[#24134b]">Automatic notifications are managed separately</h2>
                <p className="mt-0.5 text-xs text-slate-600">{analytics.automaticTemplates} system notifications ({automaticTemplates.map((item) => item.title).join(', ')}) are sent by real events such as a new message or a payment. Their switches and text are not part of campaigns, and they cannot be deleted. Campaigns never depend on them.</p></div>
            {canManageAutomatic ? <Link href="/admin/notifications/automatic" className={`${secondaryButton} shrink-0`}>Open automatic notifications</Link> : <span className="text-xs text-slate-500">You do not have access to the automatic settings.</span>}
        </aside>

        <section aria-label="Notification metrics" className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">{([['Campaign templates', analytics.draftTemplates], ['Eligible members now', analytics.eligibleRecipients], ['Templates created (14 days)', analytics.createdInRange], ['Templates updated (14 days)', analytics.updatedInRange]] as const).map(([label, value]) => <article key={label} className="rounded-2xl border border-[#e9e5f5] bg-white p-4 shadow-sm"><p className="text-xs font-medium text-slate-500">{label}</p><p className="mt-3 text-2xl font-semibold text-[#24134b]">{number(value)}</p></article>)}</section>

        <div role="tablist" aria-label="Campaigns and templates" className="inline-flex gap-1 rounded-xl bg-slate-100 p-1">
            {([['templates', 'Campaign templates'], ['campaigns', 'Campaign history']] as const).map(([id, label]) => <button key={id} type="button" role="tab" id={`tab-${id}`} aria-selected={tab === id} aria-controls={`panel-${id}`} onClick={() => setTab(id)} className={`h-10 rounded-lg px-4 text-sm font-semibold ${tab === id ? 'bg-white text-violet-800 shadow-sm' : 'text-slate-500 hover:text-slate-800'}`}>{label}</button>)}
        </div>

        {tab === 'campaigns' ? <div id="panel-campaigns" role="tabpanel" aria-labelledby="tab-campaigns"><CampaignHistory initial={campaigns} refreshKey={campaigns} /></div> : <section id="panel-templates" role="tabpanel" aria-labelledby="tab-templates" className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm admin-table-panel">
            <form noValidate onSubmit={applySearch} className="admin-table-toolbar flex flex-wrap items-end gap-3 border-b border-slate-100 p-4">
                <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Search<span className="relative"><Search aria-hidden="true" className="pointer-events-none absolute left-3 top-3.5 size-4 text-slate-400" /><input type="search" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Title or message" className={`${inputClass} w-56 pl-9`} /></span></label>
                <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Category<select value={filters.category ?? ''} onChange={(event) => query({ category: event.target.value })} className={`${inputClass} w-40`}><option value="">All</option>{options.categories.map((item) => <option key={item} value={item}>{titleCase(item)}</option>)}</select></label>
                <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Purpose<select value={filters.purpose ?? ''} onChange={(event) => query({ purpose: event.target.value })} className={`${inputClass} w-40`}><option value="">All</option>{options.purposes.map((item) => <option key={item} value={item}>{titleCase(item)}</option>)}</select></label>
                <label className="grid gap-1.5 text-[11px] font-semibold text-slate-500">Status<select value={filters.enabled ?? ''} onChange={(event) => query({ enabled: event.target.value })} className={`${inputClass} w-36`}><option value="">All</option><option value="1">Enabled</option><option value="0">Disabled</option></select></label>
                <div className="admin-table-toolbar-actions"><button type="submit" className={primaryButton}>Search</button>{hasFilters && <button type="button" onClick={() => { setSearch(''); router.get('/admin/notification-templates', {}, { replace: true }); }} className={secondaryButton}>Clear</button>}</div>
            </form>
            <div role="region" aria-label="Campaign templates table. Scroll horizontally to view all columns." tabIndex={0} className="admin-table-scroll overflow-x-auto">
                <table className="w-full min-w-[960px] text-left"><thead className="bg-slate-50/70 text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th scope="col" className="px-5 py-3">Template</th><th scope="col" className="px-4 py-3">Message</th><th scope="col" className="px-4 py-3">Purpose</th><th scope="col" className="px-4 py-3">Enabled</th><th scope="col" className="px-4 py-3">Delivery</th><th scope="col" className="px-5 py-3 text-right">Actions</th></tr></thead>
                    <tbody className="divide-y divide-slate-100">{templates.data.map((template) => <tr key={template.id} className="align-top hover:bg-violet-50/35">
                        <td className="px-5 py-4"><p className="text-sm font-semibold text-slate-800">{template.title}</p><p className="mt-1 text-[11px] text-slate-400">{titleCase(template.category)} · #{template.id} · {stamp(template.updatedAt)}</p>{(template.titleBoys || template.titleGirls) && <p className="mt-1"><Badge tone="violet">Boys/girls versions</Badge></p>}</td>
                        <td className="max-w-[360px] px-4 py-4"><p className="line-clamp-2 whitespace-pre-wrap text-sm text-slate-600">{template.message}</p></td>
                        <td className="px-4 py-4"><Badge tone={template.purpose === 'promotional' ? 'amber' : 'green'}>{titleCase(template.purpose)}</Badge></td>
                        <td className="px-4 py-3"><Toggle checked={template.enabled} label={`${template.enabled ? 'Disable' : 'Enable'} ${template.title}`} onChange={() => startAction('toggle', template)} /></td>
                        <td className="px-4 py-4 text-xs text-slate-600"><span className="block">{number(template.stats.stored)} stored</span><span className="block">{number(template.stats.accepted)} accepted by FCM · {number(template.stats.failed)} failed</span><span className="block">{number(template.stats.opened)} opened · {number(template.stats.clicked)} clicked</span></td>
                        <td className="px-5 py-3 text-right"><div className="inline-flex items-center gap-1">
                            <button type="button" disabled={!template.enabled} onClick={() => setSending({ templateId: template.id })} aria-label={`Send ${template.title} as a campaign`} title={template.enabled ? 'Send as a campaign' : 'Enable the template to send it'} className="admin-table-action disabled:opacity-40"><Send aria-hidden="true" className="size-4" /></button>
                            <button type="button" onClick={() => setPreviewing(template)} aria-label={`Preview ${template.title}`} title="Preview" className="admin-table-action"><Eye aria-hidden="true" className="size-4" /></button>
                            {(template.kind !== 'automatic' || canManageAutomatic) && <button type="button" onClick={() => setEditing(template)} aria-label={`Edit ${template.title}`} title="Edit" className="admin-table-action"><Pencil aria-hidden="true" className="size-4" /></button>}
                            <button type="button" onClick={() => startAction('duplicate', template)} aria-label={`Duplicate ${template.title}`} title="Duplicate" className="admin-table-action"><Copy aria-hidden="true" className="size-4" /></button>
                            {template.deletable && <button type="button" onClick={() => startAction('delete', template)} aria-label={`Delete ${template.title}`} title="Delete" className="admin-table-action text-rose-600"><Trash2 aria-hidden="true" className="size-4" /></button>}
                        </div></td></tr>)}
                        {templates.data.length === 0 && <tr><td colSpan={6} className="px-6 py-14 text-center"><span className="mx-auto grid size-11 place-items-center rounded-2xl bg-violet-50 text-violet-600"><BellRing aria-hidden="true" className="size-5" /></span><p className="mt-3 text-sm font-semibold text-slate-700">{hasFilters ? 'No templates match these filters' : 'No campaign templates yet'}</p><p className="mt-1 text-xs text-slate-400">{hasFilters ? 'Change or clear the filters.' : 'Run the notification template seeder or create one with New template.'}</p></td></tr>}
                    </tbody></table></div>
            <AdminTablePagination pagination={templates} />
        </section>}
    </div>

    {editing !== null && <TemplateDialog template={editing === 'new' ? null : editing} mode="campaign" options={options} onClose={() => setEditing(null)} />}
    {sending && <CampaignDialog templates={campaignTemplates} options={options} initialTemplateId={sending.templateId} onClose={() => setSending(null)} />}
    {previewing && <TemplatePreviewModal template={previewing} onClose={() => setPreviewing(null)} />}
    {action && actionText && <ReasonDialog title={actionText.title} description={actionText.description} confirmLabel={actionText.label} tone={actionText.tone} processing={processing} error={actionError} onConfirm={runAction} onCancel={() => { if (!processing) setAction(null); }} />}
    </AdminLayout>;
}
