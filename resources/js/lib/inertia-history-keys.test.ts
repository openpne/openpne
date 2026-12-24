import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";

test("the Classic login screen drops the names Inertia keeps the key of the history under", () => {
    const client = readFileSync(
        "node_modules/@inertiajs/core/dist/index.js",
        "utf8",
    );
    const names =
        /historySessionStorageKeys = \{\s*key: "(\w+)",\s*iv: "(\w+)"\s*\}/.exec(
            client,
        );
    const screen = readFileSync("resources/views/auth/login.blade.php", "utf8");

    assert.ok(names);
    for (const name of names.slice(1)) {
        assert.ok(screen.includes(`sessionStorage.removeItem('${name}')`));
    }
});
