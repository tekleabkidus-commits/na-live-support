// Doc 02 §13: strength is a WORD, never only a color. Weak is "the server will refuse it"
// (below the company's own minimum length); the meter advises, the server decides.
export type PasswordStrength = 'weak' | 'fair' | 'strong';

export function passwordStrength(password: string, minLength: number): PasswordStrength | null {
    if (password === '') return null;
    if (password.length < minLength) return 'weak';

    const classes = [/[a-z]/, /[A-Z]/, /\d/, /[^A-Za-z0-9]/].filter((kind) =>
        kind.test(password),
    ).length;

    return password.length >= minLength + 4 && classes >= 3 ? 'strong' : 'fair';
}
