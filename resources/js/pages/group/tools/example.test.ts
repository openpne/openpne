import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { test } from 'node:test';
import { findings } from './check.ts';
import { exampleRecords } from './example.ts';

const people = [{ id: 7, name: 'A' }, { id: -1, name: 'B' }, { id: -2, name: 'C' }, { id: -3, name: 'D' }];
const sunday = new Date(2027, 0, 3, 9);
const data = (value: unknown) => JSON.parse(exampleRecords([value], people, sunday)[0]!.data) as unknown;

test('an example is filled in with its people and its days', () => {
    assert.deepEqual(data({ who: ['{0}', '{1}'], a: '{id2}', on: '{day-3}', from: '{monday}', yen: 5, none: null, text: 'a {0} b' }), {
        who: [people[0], people[1]],
        a: -2,
        on: '2026-12-31',
        from: '2026-12-28',
        yen: 5,
        none: null,
        text: 'a {0} b',
    });
});

test('what ships passes the check a pasted page has to pass, and its examples fill in', () => {
    const root = new URL('../../../../mini-apps/', import.meta.url);
    for (const locale of readdirSync(root)) {
        const { samples } = JSON.parse(readFileSync(new URL(`${locale}/samples.json`, root), 'utf8')) as { samples: { key: string; records: unknown[] }[] };
        assert.ok(samples.length > 0);
        for (const { key, records } of samples) {
            assert.deepEqual(findings(readFileSync(new URL(`${locale}/${key}.html`, root), 'utf8')), [], key);
            assert.doesNotMatch(JSON.stringify(exampleRecords(records, people, sunday)), /\{(id|day|monday)?[+-]?\d*\}/, key);
        }
    }
});
