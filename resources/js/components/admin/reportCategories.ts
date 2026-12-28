const categoryLabels: Record<string, string> = {
    minor_involved: 'Minor involved',
    child_exploitation: 'Child exploitation',
    csam: 'Child sexual abuse material',
    grooming_solicitation: 'Grooming or solicitation of a minor',
    serious_safety: 'Serious safety concern',
    offline_meeting_solicitation: 'Paid offline meeting solicitation',
};

export const categoryLabel = (value: string) => categoryLabels[value] ?? value.replace(/_/g, ' ');

/** Categories only child safety reviewers may open; every other report lives in the ordinary queue. */
export const isChildSafetyCategory = (value: string) => ['minor_involved', 'child_exploitation', 'csam', 'grooming_solicitation'].includes(value);
