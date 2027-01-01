/** What SecurityPageController sends for the change-password card. */
export interface PasswordCardProps {
    expired: boolean;
    minLength: number;
    /** The company's password rules in words, already translated. */
    rules: string[];
    copy: {
        title: string;
        expiredNotice: string;
        currentLabel: string;
        passwordLabel: string;
        confirmLabel: string;
        needsTitle: string;
        submit: string;
        done: string;
        mismatch: string;
        failed: string;
        continue: string;
        showPassword: string;
        hidePassword: string;
        strengthLabel: string;
        strengthWeak: string;
        strengthFair: string;
        strengthStrong: string;
    };
}
