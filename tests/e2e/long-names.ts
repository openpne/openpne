import { existsSync, mkdirSync, readFileSync, renameSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { expect, seed, type SignIn } from './fixtures';
import { SITE_DIR } from './site/env';

export type Records = Record<'friend' | 'group' | 'topic' | 'event' | 'diary' | 'post' | 'message', number>;

const SEEDED = join(SITE_DIR, 'long-names.json');

/**
 * The member with long names on every screen, and those screens. A site takes this seed once, as a group's name is its
 * own, so the first test that asks makes it and the others, whichever worker they run in, wait for it.
 */
export async function longNames(): Promise<SignIn & { records: Records }> {
    let first = true;
    try {
        mkdirSync(`${SEEDED}.lock`);
    } catch {
        first = false;
    }
    if (first) {
        writeFileSync(`${SEEDED}.part`, JSON.stringify(seed('long-names')));
        renameSync(`${SEEDED}.part`, SEEDED);
    }
    await expect.poll(() => existsSync(SEEDED), { message: 'the rows with long names', timeout: 30_000 }).toBe(true);

    return JSON.parse(readFileSync(SEEDED, 'utf8')) as SignIn & { records: Records };
}
