export type UserUpdateEvent = { userIds: number[]; fields: string[] };

/** Fields that change what the Users/Hosts list counts or renders. */
export const LIST_FIELDS = ['status', 'presence_status', 'is_verified', 'account_type', 'order_number', 'name', 'profile_image_path', 'created', 'deleted'];

/** An empty `userIds` means "refresh everything". */
export function affectsUser(event: UserUpdateEvent, userId: number): boolean {
    return event.userIds.length === 0 || event.userIds.includes(userId);
}

export function shouldReloadList(event: UserUpdateEvent, visibleIds: number[]): boolean {
    if (event.userIds.length === 0) return true;
    if (event.userIds.some((id) => visibleIds.includes(id))) return true;
    return event.fields.some((field) => LIST_FIELDS.includes(field));
}

/** Keys of `current` whose value differs from `original` (strict comparison, compared only over `keys`). */
export function changedFields<T extends Record<string, unknown>>(original: T, current: T, keys: (keyof T)[] = Object.keys(current) as (keyof T)[]): (keyof T)[] {
    return keys.filter((key) => original[key] !== current[key]);
}
