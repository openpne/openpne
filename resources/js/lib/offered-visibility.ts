/** Kept writing whose audience the site has stopped offering goes to the one a new entry starts with, as the field shows. */
export function withOfferedVisibility<T extends { visibility: string }>(fields: T, options: { value: string }[], otherwise: string): T {
    return options.some(({ value }) => value === fields.visibility) ? fields : { ...fields, visibility: otherwise };
}
