const assert = require('node:assert/strict');
const { createHash, randomBytes } = require('node:crypto');
const { mkdirSync } = require('node:fs');
const { execFileSync } = require('node:child_process');
const { chromium, expect } = require('@playwright/test');

// Run in a disposable checkout against that checkout's local dev server.
const origin = 'http://127.0.0.1:8080';
const user = `browser-${randomBytes(8).toString('hex')}`;
const token = randomBytes(32).toString('hex');
const hash = value => createHash('sha256').update(value).digest('hex');

async function main() {
    // Refuse to run against an existing inbox: the CLI imports all collections.
    mkdirSync('storage', { mode: 0o700 });
    mkdirSync(`storage/${hash(user)}_${hash(token)}`, { mode: 0o700 });
    const browser = await chromium.launch();
    try {
        for (const [width, height] of [[320, 720], [1280, 900]]) {
            const page = await browser.newPage({ viewport: { width, height } });
            try {
                await page.goto(origin);
                await expect(page.getByRole('heading', { name: 'Meine Sammlung' })).toBeVisible();
                await page.getByLabel('Benutzername').fill(user);
                await page.getByLabel('API-Token').fill('wrong');
                await page.getByRole('button', { name: 'Suchen' }).click();
                await expect(page.getByRole('status')).toHaveText('Bitte Benutzername und Token prüfen.');
                await page.getByLabel('API-Token').fill(token);
                if (width === 320) {
                    await page.getByRole('button', { name: 'Suchen' }).click();
                    await expect(page.getByRole('status')).toHaveText('Noch keine URIs importiert.');
                    for (let i = 1; i <= 26; i++) {
                        const response = await fetch(`${origin}/users/${user}/urls`, {
                            method: 'POST', headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
                            body: JSON.stringify({ url: `https://example.org/${'a'.repeat(240)}/${i}` }),
                        });
                        assert.equal(response.status, 201, `Submission ${i} failed: HTTP ${response.status}`);
                    }
                    const stats = JSON.parse(execFileSync('php', ['bin/import.php'], { encoding: 'utf8' }));
                    assert.equal(stats.imported, 26);
                }
                const items = page.getByRole('listitem');
                const term = page.getByLabel('Suchbegriff');
                await term.fill('not-in-fixtures');
                await term.press('Enter');
                await expect(page.getByRole('status')).toContainText('Keine Treffer.');
                await term.fill('');
                await term.press('Enter');
                await expect(items).toHaveCount(25);
                assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), true, `horizontal overflow at ${width}px`);
                await page.getByRole('button', { name: 'Weiter' }).press('Enter');
                await expect(items).toHaveCount(1);
                await expect(page.getByRole('status')).toBeFocused();
                await page.getByRole('button', { name: 'Zurück' }).press('Enter');
                await expect(items).toHaveCount(25);
                await page.getByRole('button', { name: 'Eingaben leeren' }).click();
                await expect(items).toHaveCount(0);
                await expect(page.getByLabel('API-Token')).toHaveValue('');
                await expect(page.getByLabel('Benutzername')).toBeFocused();
                console.log(`Collection acceptance passed at ${width}px`);
            } finally {
                await page.close();
            }
        }
    } finally {
        await browser.close();
    }
}

main().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
