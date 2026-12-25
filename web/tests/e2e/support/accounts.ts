import fs from 'node:fs';
import path from 'node:path';

export type Account = { email: string; password: string; name: string; id: number; totp?: string };
/**
 * Beside pro and free, customers that one journey each changes. guard and buyer (Free) are signed in by their journey:
 * security turns on two-step sign-in and signs out everywhere; plans moves the buyer to Pro. styler (appearance), sweep
 * (every page, menu and dialog) and librarian (the Library, which deletes and restores recordings) are Pro with the
 * demo library, uploader (upload) is Pro without it: those four are signed in once, like pro and free. (An upload in
 * pro's library would change the Library's counts and pictures; a recording deleted there would vanish under the
 * recording journey running beside it.)
 * ownAdmin is a super admin for the sign-in journey alone: it types a wrong authenticator code, and five of those in 15
 * minutes would lock the admin the projects share.
 */
export type ProjectAccounts = {
    language: 'en' | 'ur';
    pro: Account;
    free: Account;
    guard: Account;
    buyer: Account;
    styler: Account;
    sweep: Account;
    uploader: Account;
    librarian: Account;
    ownAdmin: Account;
};
/** flags: the interface flags the seed turned on for everyone (none listed in data an older seed left). */
export type Accounts = { admin: Account; flags?: string[]; projects: Record<string, ProjectAccounts> };

const state = path.resolve(import.meta.dirname, '../.state');

/** The seeded accounts (support/seed.php writes them). */
export function accounts(): Accounts {
    return JSON.parse(fs.readFileSync(path.join(state, 'accounts.json'), 'utf8')) as Accounts;
}

/** Where an account's signed-in cookies are kept. */
export function statePath(account: Account): string {
    return path.join(state, 'cookies', `${account.email}.json`);
}
