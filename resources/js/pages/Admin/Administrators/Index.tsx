import AdminConfirmDialog from '@/components/admin/AdminConfirmDialog';
import AdminReasonDialog from '@/components/admin/AdminReasonDialog';
import AdminLayout from '@/components/admin/AdminLayout';
import AdminTableStatus from '@/components/admin/AdminTableStatus';
import AdminTablePagination from '@/components/admin/AdminTablePagination';
import { Head, router, useForm } from '@inertiajs/react';
import { Shield, ShieldOff } from 'lucide-react';
import { useState, type FormEvent } from 'react';

type Role = { id: number; name: string; slug: string };
type Admin = { id: number; name: string; email: string; isActive: boolean; mfaEnrolled: boolean; roles: Role[] };
type Permission = { id: number; name: string; slug: string };
type PermissionGroup = { module: string; permissions: Permission[] };
type EditableRole = Role & { permissionIds: number[] };
type Props = { admins: { data: Admin[]; links: { url: string | null; label: string; active: boolean }[]; from: number | null; to: number | null; total: number }; roles: Role[]; actorId: number; canEditRoles: boolean; canResetMfa: boolean; permissionGroups: PermissionGroup[]; editableRoles: EditableRole[] };

function RolePermissionEditor({ role, groups }: { role: EditableRole; groups: PermissionGroup[] }) {
    const form = useForm({ permission_ids: role.permissionIds, reason: '' });
    const [confirming, setConfirming] = useState(false);
    const submit = (event: FormEvent<HTMLFormElement>) => { event.preventDefault(); setConfirming(true); };
    const confirmSave = () => {
        form.patch(`/admin/administrators/roles/${role.id}/permissions`, { preserveScroll: true, onSuccess: () => { setConfirming(false); form.setData('reason', ''); }, onError: () => setConfirming(false) });
    };
    const reason = form.data.reason.trim();

    return <><form noValidate onSubmit={submit} className="rounded-2xl border border-[#e9e5f5] bg-white p-5 shadow-sm"><header className="flex flex-wrap items-start justify-between gap-3"><div><h3 className="text-base font-semibold text-[#24134b]">{role.name}</h3><p className="mt-1 text-[11px] text-slate-400">{role.slug} · {form.data.permission_ids.length} permissions</p></div><button disabled={form.processing} className="h-9 rounded-lg bg-[#6c4dff] px-3 text-xs font-semibold text-white disabled:opacity-50">{form.processing ? 'Saving…' : 'Save permissions'}</button></header>
        <div className="mt-4 grid gap-4 sm:grid-cols-2">{groups.map((group) => <fieldset key={group.module} className="min-w-0"><legend className="text-[10px] font-bold uppercase tracking-wider text-slate-400">{group.module}</legend><div className="mt-2 space-y-2">{group.permissions.map((permission) => <label key={permission.id} className="flex items-start gap-2 text-xs leading-5 text-slate-600"><input type="checkbox" checked={form.data.permission_ids.includes(permission.id)} aria-invalid={Boolean(form.errors.permission_ids)} onChange={(event) => form.setData('permission_ids', event.target.checked ? [...form.data.permission_ids, permission.id] : form.data.permission_ids.filter((id) => id !== permission.id))} className="mt-1 rounded border-slate-300 text-violet-600 focus:ring-violet-500" /><span>{permission.name}<span className="ml-1 text-[10px] text-slate-400">{permission.slug}</span></span></label>)}</div></fieldset>)}</div>{form.errors.permission_ids && <small className="text-rose-700">{form.errors.permission_ids}</small>}
        <label className="mt-4 grid gap-1.5 text-xs font-semibold text-slate-600">Change reason <span className="font-normal text-rose-600">Required · 10–1000 characters</span><input minLength={10} maxLength={1000} aria-invalid={Boolean(form.errors.reason)} value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} placeholder="Document the approved access change." className="h-10 rounded-lg border border-slate-200 px-3 text-sm font-normal" />{form.errors.reason && <small className="text-rose-700">{form.errors.reason}</small>}</label>
    </form>
    {confirming && <AdminConfirmDialog title={`Save permissions for “${role.name}”?`} description={`This role will have ${form.data.permission_ids.length} ${form.data.permission_ids.length === 1 ? 'permission' : 'permissions'}. Everyone with this role gets the change on their next request.${reason ? ` Reason: “${reason}”` : ''}`} confirmLabel="Save permissions" tone="warning" processing={form.processing} onConfirm={confirmSave} onCancel={() => setConfirming(false)} />}
    </>;
}

function MfaCell({ admin, self, canReset }: { admin: Admin; self: boolean; canReset: boolean }) {
    const [open, setOpen] = useState(false);
    const [processing, setProcessing] = useState(false);
    const [error, setError] = useState<string>();
    const reset = (reason: string) => router.post(`/admin/administrators/${admin.id}/mfa-reset`, { reason }, { preserveScroll: true, onStart: () => { setProcessing(true); setError(undefined); }, onError: (errors) => setError(errors.reason ?? 'The reset could not be completed.'), onSuccess: () => setOpen(false), onFinish: () => setProcessing(false) });

    return <td className="px-4 py-4 text-xs text-slate-600"><p className={admin.mfaEnrolled ? 'font-semibold text-emerald-700' : 'font-semibold text-amber-700'}>{admin.mfaEnrolled ? 'Enabled' : 'Setup pending'}</p>{canReset && !self && <button type="button" onClick={() => setOpen(true)} className="mt-2 inline-flex items-center gap-1.5 rounded-lg border border-slate-200 px-2.5 py-1.5 text-[11px] font-semibold text-slate-600 hover:bg-slate-50"><ShieldOff className="size-3.5" />Reset MFA</button>}{open && <AdminReasonDialog title={`Reset two-factor for ${admin.name}?`} description="They are signed out everywhere and must enrol again at their next sign in. You will be asked for an authentication code first." confirmLabel="Reset MFA" processing={processing} error={error} onConfirm={reset} onCancel={() => setOpen(false)} />}</td>;
}

function AdminRoleRow({ admin, roles, actorId, canResetMfa }: { admin: Admin; roles: Role[]; actorId: number; canResetMfa: boolean }) {
    const assignedRoleId = admin.roles[0]?.id;
    const currentRole = roles.some((role) => role.id === assignedRoleId) ? assignedRoleId ?? '' : '';
    const form = useForm({ role_id: currentRole, reason: '' });
    const [confirming, setConfirming] = useState(false);
    const submit = (event: FormEvent<HTMLFormElement>) => { event.preventDefault(); setConfirming(true); };
    const confirmAssign = () => {
        form.patch(`/admin/administrators/${admin.id}/role`, { preserveScroll: true, onSuccess: () => { setConfirming(false); form.setData('reason', ''); }, onError: () => setConfirming(false) });
    };
    const newRoleName = roles.find((role) => role.id === form.data.role_id)?.name;
    const reason = form.data.reason.trim();
    const self = admin.id === actorId;

    return <tr className="align-top hover:bg-violet-50/25"><td className="px-5 py-4"><p className="text-sm font-semibold text-slate-800">{admin.name}{self && <span className="ml-2 text-[10px] font-medium text-violet-700">You</span>}</p><p className="mt-1 text-xs text-slate-500">{admin.email}</p></td><td className="px-4 py-4"><AdminTableStatus status={admin.isActive ? 'Active' : 'Inactive'} /></td><td className="px-4 py-4 text-xs text-slate-600">{admin.roles.map((role) => role.name).join(', ') || 'No role'}</td><MfaCell admin={admin} self={self} canReset={canResetMfa} /><td className="px-4 py-4">{self ? <p className="text-xs text-slate-400">Self role changes are blocked.</p> : <><form noValidate onSubmit={submit} className="grid min-w-56 gap-2"><select aria-label={`New role for ${admin.name}`} aria-invalid={Boolean(form.errors.role_id)} value={form.data.role_id} onChange={(event) => form.setData('role_id', Number(event.target.value))} className="h-9 rounded-lg border border-slate-200 bg-white px-2 text-xs"><option value="" disabled>Select role</option>{roles.map((role) => <option key={role.id} value={role.id}>{role.name}</option>)}</select>{form.errors.role_id && <small className="text-rose-700">{form.errors.role_id}</small>}<input aria-label={`Reason for ${admin.name}`} minLength={10} maxLength={1000} aria-invalid={Boolean(form.errors.reason)} value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} placeholder="Change reason (required)" className="h-9 rounded-lg border border-slate-200 px-2 text-xs" />{form.errors.reason && <small className="text-rose-700">{form.errors.reason}</small>}<button disabled={form.processing || !roles.length} className="h-9 rounded-lg bg-[#6c4dff] px-3 text-xs font-semibold text-white disabled:opacity-50">{form.processing ? 'Saving…' : 'Assign role'}</button></form>{confirming && <AdminConfirmDialog title={`Change role for ${admin.name}?`} description={`${admin.name} will move from ${admin.roles.map((role) => role.name).join(', ') || 'no role'} to ${newRoleName ?? 'the selected role'}, and their access changes on their next request.${reason ? ` Reason: “${reason}”` : ''}`} confirmLabel="Assign role" tone="warning" processing={form.processing} onConfirm={confirmAssign} onCancel={() => setConfirming(false)} />}</>}</td></tr>;
}

export default function AdministratorIndex({ admins, roles, actorId, canEditRoles, canResetMfa, permissionGroups, editableRoles }: Props) {
    return <AdminLayout><Head title="Administrator access" /><div className="space-y-6"><div><p className="text-sm font-medium text-[#705caa]">Access control</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.035em] text-[#24134b]">Administrators</h1><p className="mt-2 text-sm text-slate-500">Review access and assign roles to provisioned accounts.</p></div>
        <div className="flex items-start gap-3 rounded-xl border border-violet-100 bg-violet-50/60 p-4 text-xs leading-5 text-violet-900/75"><Shield className="mt-0.5 size-4 shrink-0" /><p>Role grants cannot exceed your own permissions. You cannot change your own role or remove the last active Super Admin. Create administrator accounts through the secure CLI prompt.</p></div>
        <section className="overflow-hidden rounded-2xl border border-[#e9e5f5] bg-white shadow-sm admin-table-panel"><div role="region" aria-label="Administrator access table. Scroll horizontally to view all columns." tabIndex={0} className="admin-table-scroll overflow-x-auto"><table className="w-full min-w-[800px] text-left"><thead className="bg-slate-50/70 text-[10px] font-bold uppercase tracking-[.12em] text-slate-400"><tr><th className="px-5 py-3">Administrator</th><th className="px-4 py-3">Status</th><th className="px-4 py-3">Current role</th><th className="px-4 py-3">Two-factor</th><th className="px-4 py-3">Assign role</th></tr></thead><tbody className="divide-y divide-slate-100">{admins.data.map((admin) => <AdminRoleRow key={admin.id} admin={admin} roles={roles} actorId={actorId} canResetMfa={canResetMfa} />)}{!admins.data.length && <tr><td colSpan={5} className="px-6 py-14 text-center"><p className="text-sm font-semibold text-slate-700">No administrator accounts</p><p className="mt-1 text-xs text-slate-400">Provision the initial account through the operator CLI.</p></td></tr>}</tbody></table></div>
            <AdminTablePagination pagination={admins} />
        </section>
        {canEditRoles && <section className="space-y-4"><div><h2 className="text-xl font-semibold text-[#24134b]">Role permissions</h2><p className="mt-1 text-xs text-slate-500">Permission changes take effect on subsequent requests and create an immutable audit record.</p></div>{editableRoles.map((role) => <RolePermissionEditor key={role.id} role={role} groups={permissionGroups} />)}</section>}
    </div></AdminLayout>;
}
