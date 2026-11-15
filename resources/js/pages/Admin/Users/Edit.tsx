import AdminLayout from '@/components/admin/AdminLayout';
import AdminDatePicker from '@/components/admin/AdminDatePicker';
import { AdminDetailPage, AdminDetailSection } from '@/components/admin/AdminDetailPage';
import UserProfileAvatar from '@/components/admin/UserProfileAvatar';
import { Head, Link, useForm } from '@inertiajs/react';
import { FileImage, FileText, Save, UserRound } from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';

type Props = {
    user: {
        id: number;
        name: string;
        profileImageUrl: string | null;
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

const inputClass = 'mt-1.5 block h-11 min-w-0 w-full max-w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm text-slate-800 outline-none transition focus:border-violet-400 focus:ring-4 focus:ring-violet-100';

export default function UserEdit({ user, filters }: Props) {
    const [imagePreview, setImagePreview] = useState<string | null>(null);
    const form = useForm({
        name: user.name,
        profile_image: null as File | null,
        account_type: user.profile.accountType,
        date_of_birth: user.profile.dateOfBirth,
        city: user.profile.city,
        occupation: user.profile.occupation,
        bio: user.profile.bio,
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
    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        form.transform((data) => ({ ...data, _method: 'patch' }));
        form.post(`/admin/users/${user.id}`, { preserveScroll: true, forceFormData: true });
    };

    return <AdminLayout>
        <Head title={`Edit user ${user.id}`} />
        <AdminDetailPage className="max-w-3xl" backHref={backHref} backLabel="Back to user" eyebrow={`User account · #${user.id}`} title="Edit user details" description="Changes are recorded with your reason. Email, password, and account status are managed separately." leading={<UserProfileAvatar src={imagePreview ?? user.profileImageUrl} name={user.name} alt={`${user.name} profile image preview`} className="size-14 rounded-2xl" />}>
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

                <AdminDetailSection title="Profile details" description="Edit the fields that are available for this account." icon={<UserRound aria-hidden="true" className="size-4" />}>
                    <div className="grid min-w-0 gap-x-4 gap-y-4 sm:grid-cols-2">
                        <label className="min-w-0 text-sm font-medium text-slate-700">Name<input autoComplete="off" maxLength={255} aria-invalid={Boolean(form.errors.name)} value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} className={inputClass} />{form.errors.name && <span role="alert" className="mt-1 block break-words text-xs text-rose-700">{form.errors.name}</span>}</label>
                        <label className="min-w-0 text-sm font-medium text-slate-700">Account type<input maxLength={24} aria-invalid={Boolean(form.errors.account_type)} value={form.data.account_type} onChange={(event) => form.setData('account_type', event.target.value)} className={inputClass} />{form.errors.account_type && <span role="alert" className="mt-1 block break-words text-xs text-rose-700">{form.errors.account_type}</span>}</label>
                        <label className="grid min-w-0 gap-1.5 text-sm font-medium text-slate-700">Date of birth<AdminDatePicker ariaLabel="Date of birth" invalid={Boolean(form.errors.date_of_birth)} max={new Date().toISOString().slice(0, 10)} value={form.data.date_of_birth} onChange={(value) => form.setData('date_of_birth', value)} />{form.errors.date_of_birth && <span role="alert" className="break-words text-xs text-rose-700">{form.errors.date_of_birth}</span>}</label>
                        <label className="min-w-0 text-sm font-medium text-slate-700">City<input maxLength={120} aria-invalid={Boolean(form.errors.city)} value={form.data.city} onChange={(event) => form.setData('city', event.target.value)} className={inputClass} />{form.errors.city && <span role="alert" className="mt-1 block break-words text-xs text-rose-700">{form.errors.city}</span>}</label>
                        <label className="min-w-0 text-sm font-medium text-slate-700 sm:col-span-2">Occupation<input maxLength={160} aria-invalid={Boolean(form.errors.occupation)} value={form.data.occupation} onChange={(event) => form.setData('occupation', event.target.value)} className={inputClass} />{form.errors.occupation && <span role="alert" className="mt-1 block break-words text-xs text-rose-700">{form.errors.occupation}</span>}</label>
                        <label className="min-w-0 text-sm font-medium text-slate-700 sm:col-span-2">Bio<textarea rows={4} maxLength={5000} aria-invalid={Boolean(form.errors.bio)} value={form.data.bio} onChange={(event) => form.setData('bio', event.target.value)} className={`${inputClass} h-auto min-h-28 resize-y`} />{form.errors.bio && <span role="alert" className="mt-1 block break-words text-xs text-rose-700">{form.errors.bio}</span>}</label>
                    </div>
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
    </AdminLayout>;
}
