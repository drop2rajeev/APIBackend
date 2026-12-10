// Access sets ({ areas: { sales: 'edit', … }, money: bool }) shared by the department and person editors.

/** A plain copy the form can change; structuredClone refuses Vue's reactive objects. */
export function copyPermissions(permissions) {
    return {
        areas: { ...permissions.areas },
        money: permissions.money,
    };
}

/** Every area at "none" and no money: the start of a new department. */
export function blankPermissions(areas) {
    return {
        areas: Object.fromEntries(areas.map((area) => [area.key, 'none'])),
        money: false,
    };
}

const LEVEL_ORDER = ['none', 'view', 'edit', 'approve'];

/** Whether the access reaches the level in the area; higher levels include the lower ones (same rule as the API). */
export function reaches(access, area, level) {
    return LEVEL_ORDER.indexOf(access?.areas?.[area] ?? 'none') >= LEVEL_ORDER.indexOf(level);
}

/** Whether every level and the money flag of granted stay within what holder has: nobody grants more than they hold. */
export function isWithin(granted, holder) {
    const isAreaWithin = Object.entries(granted.areas).every(([area, level]) => reaches(holder, area, level));

    return isAreaWithin && (!granted.money || holder.money);
}
