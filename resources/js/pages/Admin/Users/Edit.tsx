import AdminLayout from '@/components/admin/AdminLayout';
import AdminConfirmDialog from '@/components/admin/AdminConfirmDialog';
import AdminDatePicker from '@/components/admin/AdminDatePicker';
import { AdminDetailPage, AdminDetailSection } from '@/components/admin/AdminDetailPage';
import UserProfileAvatar from '@/components/admin/UserProfileAvatar';
import { Head, Link, useForm } from '@inertiajs/react';
import { FileImage, FileText, ListOrdered, PhoneCall, Save, UserRound } from 'lucide-react';
import { useEffect, useRef, useState, type FormEvent } from 'react';

type Props = {
    user: {
        id: number;
        name: string;
        phoneNumber: string | null;
        canManageContact: boolean;
        videoCallEnabled: boolean;
        audioCallEnabled: boolean;
        chatEnabled: boolean;
        isPaidHost: boolean;
        hostCallPlanId: number | null;
        defaultHostCallPlanId: number | null;
        hostCallPlan: HostCallPlanSummary | null;
        hostCallPlans: HostCallPlanSummary[];
        profileImageUrl: string | null;
        /** Listing position on the website (lower numbers first; each position belongs to one member). */
        displayPosition: number;
        /** The next position nobody uses. */
        nextFreePosition: number;
        profile: {
            accountType: string;
            dateOfBirth: string;
            city: string;
            occupation: string;
            bio: string;
        };
    };
    filters: Record<string, string>;
};

type HostCallPlanSummary = {
    id: number;
    name: string;
    chatMessageLimit: number;
    chatCoinsPerPackage: number;
    audioCoinsPerMinute: number;
    videoCoinsPerMinute: number;
    commissionPercentage: string;
    isActive: boolean;
};

const inputClass = 'mt-1.5 block h-11 min-w-0 w-full max-w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm text-slate-800 outline-none transition focus:border-violet-400 focus:ring-4 focus:ring-violet-100';

export default function UserEdit({ user, filters }: Props) {
    const [imagePreview, setImagePreview] = useState<string | null>(null);
    const positionInput = useRef<HTMLInputElement>(null);
    const form = useForm({
        name: user.name,
        phone_number: user.phoneNumber ?? '',
        host_call_plan_id: user.hostCallPlanId ?? (user.isPaidHost ? user.defaultHostCallPlanId ?? '' : ''),
        video_call_enabled: user.videoCallEnabled,
        audio_call_enabled: user.audioCallEnabled,
        chat_enabled: user.chatEnabled,
        is_paid_host: user.isPaidHost,
        profile_image: null as File | null,
        account_type: user.profile.accountType,
        date_of_birth: user.profile.dateOfBirth,
        city: user.profile.city,
        occupation: user.profile.occupation,
        bio: user.profile.bio,
        display_position: String(user.displayPosition),
        reason: '',
    });
    const params = new URLSearchParams(filters).toString();
    const backHref = `/admin/users/${user.id}${params ? `?${params}` : ''}`;
    useEffect(() => {
        const image = form.data.profile_image;
        if (!image) {
            setImagePreview(null);
            return;
        }

        const preview = URL.createObjectURL(image);
        setImagePreview(preview);
        return () => URL.revokeObjectURL(preview);
    }, [form.data.profile_image]);
    // Saving asks for confirmation first; nothing is sent until the administrator confirms.
    const [confirming, setConfirming] = useState(false);
    // A taken or invalid listing position: once the confirm dialog has closed (and handed focus back), take the
    // administrator to the field and its message.
    const positionError = form.errors.display_position;
    useEffect(() => {
        if (confirming || !positionError) return;
        positionInput.current?.focus();
        positionInput.current?.scrollIntoView({ block: 'center' });
    }, [confirming, positionError]);
    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        setConfirming(true);
    };
    const sendChanges = () => {
        form.transform((data) => {
            // Sent only when changed, so a stale form never overwrites a switch the member turned since the page loaded.
            // The keys are left out entirely: multipart turns `undefined` into an empty value.
            const { video_call_enabled, audio_call_enabled, chat_enabled, ...rest } = data;
            return {
                ...rest,
                ...(!user.canManageContact ? { phone_number: undefined } : {}),
                // Sent only when changed, so saving other details never moves the member.
                display_position: data.display_position.trim() !== '' && data.display_position !== String(user.displayPosition) ? data.display_position.trim() : undefined,
                ...(video_call_enabled !== user.videoCallEnabled ? { video_call_enabled } : {}),
                ...(audio_call_enabled !== user.audioCallEnabled ? { audio_call_enabled } : {}),
                ...(chat_enabled !== user.chatEnabled ? { chat_enabled } : {}),
                _method: 'patch',
            };
        });
        form.post(`/admin/users/${user.id}`, { preserveScroll: true, forceFormData: true, onSuccess: () => setConfirming(false), onError: () => setConfirming(false) });
    };
    const changedFields = (() => {
        const { data } = form;
        const initialPlan = user.hostCallPlanId ?? (user.isPaidHost ? user.defaultHostCallPlanId ?? '' : '');
        return [
            data.profile_image ? 'profile photo' : null,
            data.name !== user.name ? 'name' : null,
            user.canManageContact && data.phone_number !== (user.phoneNumber ?? '') ? 'phone number' : null,
            data.account_type !== user.profile.accountType ? 'account type' : null,
            data.date_of_birth !== user.profile.dateOfBirth ? 'date of birth' : null,
            data.city !== user.profile.city ? 'city' : null,
            data.occupation !== user.profile.occupation ? 'occupation' : null,
            data.bio !== user.profile.bio ? 'bio' : null,
            data.is_paid_host !== user.isPaidHost ? 'paid host setting' : null,
            data.host_call_plan_id !== initialPlan ? 'host calling plan' : null,
            data.video_call_enabled !== user.videoCallEnabled ? 'video calls' : null,
            data.audio_call_enabled !== user.audioCallEnabled ? 'audio calls' : null,
            data.chat_enabled !== user.chatEnabled ? 'chat' : null,
            data.display_position !== String(user.displayPosition) ? 'website listing position' : null,
        ].filter((field): field is string => field !== null);
    })();

    return <AdminLayout>
        <Head title={`Edit user ${user.id}`} />
        <AdminDetailPage className="max-w-3xl" backHref={backHref} backLabel="Back to user" eyebrow={`User account · #${user.id}`} title="Edit user details" description="Changes are recorded with your reason." leading={<UserProfileAvatar src={imagePreview ?? user.profileImageUrl} name={user.name} alt={`${user.name} profile image preview`} className="size-14 rounded-2xl" />}>
            <form noValidate onSubmit={submit} className="space-y-[18px]">
                <AdminDetailSection title="Profile image" description="Choose a clear square image. It updates the user avatar after saving." icon={<FileImage aria-hidden="true" className="size-4" />}>
                    <div className="flex min-w-0 flex-col gap-4 rounded-xl border border-dashed border-violet-200 bg-violet-50/40 p-4 sm:flex-row sm:items-center sm:p-5">
                        <UserProfileAvatar src={imagePreview ?? user.profileImageUrl} name={user.name} alt={`${user.name} profile image preview`} className="size-16 shrink-0 rounded-2xl border border-white shadow-sm sm:size-[72px]" />
                        <div className="min-w-0 flex-1">
                            <label htmlFor="profile-image" className="text-sm font-semibold text-slate-800">Upload a new image</label>
                            <p id="profile-image-help" className="mt-1 text-xs leading-5 text-slate-500">JPEG, PNG, or WebP · up to 5 MB · maximum 4096 × 4096 pixels</p>
                            <input id="profile-image" type="file" accept="image/jpeg,image/png,image/webp" aria-invalid={Boolean(form.errors.profile_image)} aria-describedby="profile-image-help" onChange={(event) => form.setData('profile_image', event.currentTarget.files?.[0] ?? null)} className="mt-3 block min-h-10 w-full min-w-0 max-w-full cursor-pointer text-xs text-slate-600 file:mr-2 file:min-h-10 file:max-w-full file:rounded-lg file:border-0 file:bg-violet-100 file:px-3 file:py-2 file:text-xs file:font-semibold file:text-violet-800 hover:file:bg-violet-200" />
                            {form.errors.profile_image && <span role="alert" className="mt-1 block break-words text-xs text-rose-700">{form.errors.profile_image}</span>}
                        </div>
                    </div>
                </AdminDetailSection>

                <AdminDetailSection title="Communication availability" description="Choose which communication options are available for this user." icon={<PhoneCall aria-hidden="true" className="size-4" />}>
                    <div className="grid min-w-0 gap-3 sm:grid-cols-2">
                        <RateAvailabilityToggle label="Paid community host" enabled={form.data.is_paid_host} error={form.errors.is_paid_host} onChange={(enabled) => {
                            form.setData('is_paid_host', enabled);
                            form.setData('host_call_plan_id', enabled
                                ? form.data.host_call_plan_id || user.hostCallPlanId || user.defaultHostCallPlanId || ''
                                : form.data.account_type.trim().toLowerCase() === 'girl' ? form.data.host_call_plan_id : '');
                        }} />
                        <RateAvailabilityToggle label="Video calls" enabled={form.data.video_call_enabled} error={form.errors.video_call_enabled} onChange={(enabled) => form.setData('video_call_enabled', enabled)} />
                        <RateAvailabilityToggle label="Audio calls" enabled={form.data.audio_call_enabled} error={form.errors.audio_call_enabled} onChange={(enabled) => form.setData('audio_call_enabled', enabled)} />
                        <RateAvailabilityToggle label="Chat" enabled={form.data.chat_enabled} error={form.errors.chat_enabled} onChange={(enabled) => form.setData('chat_enabled', enabled)} />
                    </div>
                    {(form.errors as Record<string, string | undefined>).communication && <span role="alert" className="mt-2 block break-words text-xs text-rose-700">{(form.errors as Record<string, string | undefined>).communication}</span>}
                </AdminDetailSection>

                <AdminDetailSection title="Contact information" description="New phone numbers must be verified by the user." icon={<PhoneCall aria-hidden="true" className="size-4" />}>
                    <div className="grid min-w-0 gap-x-4 gap-y-4 sm:grid-cols-2">
                        {user.canManageContact && <label className="min-w-0 text-sm font-medium text-slate-700 sm:col-span-2">Phone number<input type="tel" autoComplete="off" inputMode="tel" maxLength={13} placeholder="+919876543210" aria-invalid={Boolean(form.errors.phone_number)} value={form.data.phone_number} onChange={(event) => form.setData('phone_number', event.target.value)} className={inputClass} />{form.errors.phone_number && <span role="alert" className="mt-1 block break-words text-xs text-rose-700">{form.errors.phone_number}</span>}</label>}
                    </div>
                </AdminDetailSection>

                {form.data.account_type.trim().toLowerCase() === 'girl' && <AdminDetailSection title="Host calling plan" description={form.data.is_paid_host
                    ? 'Select an administrator-approved plan. Prices and commission are read-only.'
                    : 'Assign an approved plan. Paid-host pricing remains off until this account is enabled as a paid community host.'} icon={<PhoneCall aria-hidden="true" className="size-4" />}>
                    <label className="grid min-w-0 gap-1.5 text-sm font-medium text-slate-700">Approved plan
                        <select required={form.data.is_paid_host} aria-invalid={Boolean(form.errors.host_call_plan_id)} value={form.data.host_call_plan_id} onChange={(event) => form.setData('host_call_plan_id', event.target.value ? Number(event.target.value) : '')} className={inputClass}>
                            <option value="">Choose a plan</option>
                            {user.hostCallPlans.map((plan) => <option key={plan.id} value={plan.id} disabled={!plan.isActive && plan.id !== user.hostCallPlanId}>{plan.name}{!plan.isActive ? ' · inactive (assigned)' : ''}</option>)}
                        </select>
                        {form.errors.host_call_plan_id && <span role="alert" className="break-words text-xs text-rose-700">{form.errors.host_call_plan_id}</span>}
                    </label>
                    {user.hostCallPlan && form.data.host_call_plan_id === user.hostCallPlan.id && <dl className="mt-3 grid min-w-0 gap-2 rounded-xl border border-violet-100 bg-violet-50/50 p-3 text-sm sm:grid-cols-2">
                        <div><dt className="text-xs text-slate-500">Chat package</dt><dd className="font-semibold text-slate-800">{user.hostCallPlan.chatCoinsPerPackage} coins / {user.hostCallPlan.chatMessageLimit} messages</dd></div>
                        <div><dt className="text-xs text-slate-500">Audio</dt><dd className="font-semibold text-slate-800">{user.hostCallPlan.audioCoinsPerMinute} coins / minute</dd></div>
                        <div><dt className="text-xs text-slate-500">Video</dt><dd className="font-semibold text-slate-800">{user.hostCallPlan.videoCoinsPerMinute} coins / minute</dd></div>
                        <div><dt className="text-xs text-slate-500">Host commission</dt><dd className="font-semibold text-slate-800">{user.hostCallPlan.commissionPercentage}%</dd></div>
                    </dl>}
                    {form.data.host_call_plan_id !== '' && user.hostCallPlans.find((plan) => plan.id === Number(form.data.host_call_plan_id)) && form.data.host_call_plan_id !== user.hostCallPlan?.id && (() => {
                        const plan = user.hostCallPlans.find((item) => item.id === Number(form.data.host_call_plan_id));
                        if (!plan) return null;
                        return <dl className="mt-3 grid min-w-0 gap-2 rounded-xl border border-violet-100 bg-violet-50/50 p-3 text-sm sm:grid-cols-2">
                            <div><dt className="text-xs text-slate-500">Chat package</dt><dd className="font-semibold text-slate-800">{plan.chatCoinsPerPackage} coins / {plan.chatMessageLimit} messages</dd></div>
                            <div><dt className="text-xs text-slate-500">Audio</dt><dd className="font-semibold text-slate-800">{plan.audioCoinsPerMinute} coins / minute</dd></div>
                            <div><dt className="text-xs text-slate-500">Video</dt><dd className="font-semibold text-slate-800">{plan.videoCoinsPerMinute} coins / minute</dd></div>
                            <div><dt className="text-xs text-slate-500">Host commission</dt><dd className="font-semibold text-slate-800">{plan.commissionPercentage}%</dd></div>
                        </dl>;
                    })()}
                </AdminDetailSection>}

                <AdminDetailSection title="Profile details" description="Edit the fields that are available for this account." icon={<UserRound aria-hidden="true" className="size-4" />}>
                    <div className="grid min-w-0 gap-x-4 gap-y-4 sm:grid-cols-2">
                        <label className="min-w-0 text-sm font-medium text-slate-700">Name<input autoComplete="off" maxLength={255} aria-invalid={Boolean(form.errors.name)} value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} className={inputClass} />{form.errors.name && <span role="alert" className="mt-1 block break-words text-xs text-rose-700">{form.errors.name}</span>}</label>
                        <label className="min-w-0 text-sm font-medium text-slate-700">Account type<input maxLength={24} aria-invalid={Boolean(form.errors.account_type)} value={form.data.account_type} onChange={(event) => {
                            const accountType = event.target.value;
                            form.setData('account_type', accountType);
                            if (accountType.trim().toLowerCase() !== 'girl' && !form.data.is_paid_host) {
                                form.setData('host_call_plan_id', '');
                            }
                        }} className={inputClass} />{form.errors.account_type && <span role="alert" className="mt-1 block break-words text-xs text-rose-700">{form.errors.account_type}</span>}</label>
                        <label className="grid min-w-0 gap-1.5 text-sm font-medium text-slate-700">Date of birth<AdminDatePicker ariaLabel="Date of birth" invalid={Boolean(form.errors.date_of_birth)} max={new Date().toISOString().slice(0, 10)} value={form.data.date_of_birth} onChange={(value) => form.setData('date_of_birth', value)} />{form.errors.date_of_birth && <span role="alert" className="break-words text-xs text-rose-700">{form.errors.date_of_birth}</span>}</label>
                        <label className="min-w-0 text-sm font-medium text-slate-700">City<input maxLength={120} aria-invalid={Boolean(form.errors.city)} value={form.data.city} onChange={(event) => form.setData('city', event.target.value)} className={inputClass} />{form.errors.city && <span role="alert" className="mt-1 block break-words text-xs text-rose-700">{form.errors.city}</span>}</label>
                        <label className="min-w-0 text-sm font-medium text-slate-700 sm:col-span-2">Occupation<input maxLength={160} aria-invalid={Boolean(form.errors.occupation)} value={form.data.occupation} onChange={(event) => form.setData('occupation', event.target.value)} className={inputClass} />{form.errors.occupation && <span role="alert" className="mt-1 block break-words text-xs text-rose-700">{form.errors.occupation}</span>}</label>
                        <label className="min-w-0 text-sm font-medium text-slate-700 sm:col-span-2">Bio<textarea rows={4} maxLength={5000} aria-invalid={Boolean(form.errors.bio)} value={form.data.bio} onChange={(event) => form.setData('bio', event.target.value)} className={`${inputClass} h-auto min-h-28 resize-y`} />{form.errors.bio && <span role="alert" className="mt-1 block break-words text-xs text-rose-700">{form.errors.bio}</span>}</label>
                    </div>
                </AdminDetailSection>

                <AdminDetailSection title="Website listing" description="Where this member appears in the website listings (Explore, Home and Online). Lower numbers are shown first, and each position belongs to one member." icon={<ListOrdered aria-hidden="true" className="size-4" />}>
                    <label className="block min-w-0 max-w-sm text-sm font-medium text-slate-700">Listing position<input ref={positionInput} type="number" inputMode="numeric" min={1} step={1} aria-invalid={Boolean(form.errors.display_position)} aria-describedby={`display-position-help${form.errors.display_position ? ' display-position-error' : ''}`} value={form.data.display_position} onChange={(event) => { form.setData('display_position', event.target.value); form.clearErrors('display_position'); }} className={inputClass} />
                        <span id="display-position-help" className="mt-1 block text-xs font-normal text-slate-500">Current position {user.displayPosition.toLocaleString('en-IN')}. Position {user.nextFreePosition.toLocaleString('en-IN')} is free (the end of the list).</span>
                        {form.errors.display_position && <span id="display-position-error" role="alert" className="mt-1 block break-words text-xs font-medium text-rose-700">{form.errors.display_position}</span>}</label>
                </AdminDetailSection>

                <AdminDetailSection title="Audit reason" description="Required for the audit record. Do not include sensitive personal information." icon={<FileText aria-hidden="true" className="size-4" />}>
                    <label className="block min-w-0 text-sm font-medium text-slate-700">Reason for change <span className="text-rose-600">*</span><textarea minLength={10} maxLength={1000} rows={4} aria-invalid={Boolean(form.errors.reason)} value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} className={`${inputClass} h-auto min-h-28 resize-y`} placeholder="Describe the operational reason (10–1000 characters)." />{form.errors.reason && <span role="alert" className="mt-1 block break-words text-xs text-rose-700">{form.errors.reason}</span>}</label>
                    <div className="mt-5 grid grid-cols-2 gap-2 border-t border-slate-100 pt-4 sm:flex sm:justify-end">
                        <Link href={backHref} className="inline-flex h-11 min-w-0 items-center justify-center rounded-xl border border-slate-200 px-3 text-sm font-semibold text-slate-600 hover:bg-slate-50 sm:min-w-[112px]">Cancel</Link>
                        <button type="submit" disabled={form.processing} className="inline-flex h-11 min-w-0 items-center justify-center gap-2 rounded-xl bg-[#6c4dff] px-3 text-sm font-semibold text-white hover:bg-[#5438e5] disabled:cursor-not-allowed disabled:opacity-60 sm:min-w-[152px]"><Save aria-hidden="true" className="size-4" />{form.processing ? 'Saving…' : 'Save changes'}</button>
                    </div>
                </AdminDetailSection>
            </form>
        </AdminDetailPage>
        {confirming && <AdminConfirmDialog
            title={`Save changes to ${user.name}’s account?`}
            description={<><p>{changedFields.length ? `Updated: ${changedFields.join(', ')}.` : 'No field changes were detected.'} The user details are saved{form.data.profile_image ? ' and the new photo replaces the current one' : ''}, and the change is recorded in the audit history.</p><p className="mt-2 rounded-lg bg-slate-50 p-2 text-xs text-slate-600"><strong>Reason:</strong> {form.data.reason.trim()}</p></>}
            confirmLabel="Save changes"
            tone="warning"
            processing={form.processing} onConfirm={sendChanges} onCancel={() => setConfirming(false)} />}
    </AdminLayout>;
}

function RateAvailabilityToggle({ label, enabled, error, onChange }: {
    label: string;
    enabled: boolean;
    error?: string;
    onChange: (enabled: boolean) => void;
}) {
    return <div className="flex min-w-0 items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-3 py-2.5">
        <div className="min-w-0">
            <p className="text-sm font-medium text-slate-700">{label}</p>
            <p className="text-xs text-slate-500">{enabled ? 'Enabled' : 'Disabled'}</p>
            {error && <span role="alert" className="mt-1 block break-words text-xs text-rose-700">{error}</span>}
        </div>
        <button type="button" role="switch" aria-checked={enabled} aria-label={label} onClick={() => onChange(!enabled)} className="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-lg focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-violet-500">
            <span aria-hidden="true" className={`relative block h-6 w-10 rounded-full transition-colors ${enabled ? 'bg-emerald-500' : 'bg-slate-300'}`}>
                <span className={`absolute left-0.5 top-1 size-4 rounded-full bg-white shadow-sm transition-transform ${enabled ? 'translate-x-[22px]' : ''}`} />
            </span>
        </button>
    </div>;
}
