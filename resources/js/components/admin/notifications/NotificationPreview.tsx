import { Bell, Link2 } from 'lucide-react';

type Props = {
    title: string;
    message: string;
    imageUrl?: string | null;
    deepLink?: string | null;
    /** Small label above the card, for example "As a boy". */
    caption?: string;
};

/** Phone-style notification card. Campaigns: what the push and inbox show. Automatic types: the inbox text only (their push is fixed generic text). */
export default function NotificationPreview({ title, message, imageUrl, deepLink, caption }: Props) {
    const empty = !title.trim() && !message.trim();
    return <figure aria-label={caption ? `Notification preview, ${caption}` : 'Notification preview'} className="mx-auto w-full max-w-[320px]">
        {caption && <figcaption className="mb-2 text-center text-[11px] font-semibold uppercase tracking-wider text-slate-400">{caption}</figcaption>}
        <div className="rounded-[28px] border border-slate-200 bg-gradient-to-b from-[#2a1658] to-[#4a2a99] p-3 shadow-inner">
            <div className="mx-auto mb-3 h-1 w-16 rounded-full bg-white/30" aria-hidden="true" />
            <div className="rounded-2xl bg-white/95 p-3 shadow-lg">
                <div className="flex items-center gap-2 text-[11px] font-semibold text-slate-500"><span className="grid size-5 place-items-center rounded-md bg-[#6c4dff] text-white"><Bell aria-hidden="true" className="size-3" /></span>LUVZY<span className="ml-auto font-normal text-slate-400">now</span></div>
                {empty ? <p className="mt-2 text-xs text-slate-400">Title and message appear here.</p> : <>
                    <p className="mt-2 break-words text-sm font-semibold text-slate-900">{title || '—'}</p>
                    <p className="mt-0.5 whitespace-pre-wrap break-words text-[13px] leading-5 text-slate-600">{message || '—'}</p>
                </>}
                {imageUrl && <img src={imageUrl} alt="" className="mt-2 max-h-40 w-full rounded-lg object-cover" />}
                {deepLink && <p className="mt-2 inline-flex items-center gap-1 rounded-md bg-violet-50 px-2 py-1 text-[11px] font-medium text-violet-800"><Link2 aria-hidden="true" className="size-3" />Opens {deepLink}</p>}
            </div>
        </div>
    </figure>;
}
