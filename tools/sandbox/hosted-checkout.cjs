// Local, opt-in Stripe Test browser check. The hosted URL is read from stdin.
const fs = require('node:fs');

async function main() {
    const { url } = JSON.parse(fs.readFileSync(0, 'utf8'));
    const target = new URL(url);
    if (target.protocol !== 'https:' || target.hostname !== 'checkout.stripe.com') return 2;
    const { chromium } = require(process.env.PRESTO_PLAYWRIGHT_MODULE);
    let browser;
    let stage = 10;
    try {
        browser = await chromium.launch({
            executablePath: process.env.PRESTO_BROWSER_EXE,
            headless: true,
            args: ['--no-first-run', '--disable-background-networking'],
        });
        stage = 11;
        const page = await browser.newPage();
        if (process.argv.includes('--preflight')) {
            await page.goto('about:blank');
            return 0;
        }
        await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 60000 });
        async function fill(selectors, value, required = true) {
            const until = Date.now() + (required ? 45000 : 3000);
            do {
                for (const frame of page.frames()) {
                    for (const selector of selectors) {
                        const field = frame.locator(selector).first();
                        if (await field.count() && await field.isVisible() && await field.isEditable()) {
                            await field.fill(value);
                            return true;
                        }
                    }
                }
                await page.waitForTimeout(500);
            } while (Date.now() < until);
            if (required) throw new Error('field unavailable');
            return false;
        }
        // Use only Stripe's documented synthetic card and synthetic contact details.
        stage = 12;
        await fill(['input[autocomplete="email"]', 'input[name="email"]', '#email'], 'presto-synthetic@example.com', false);
        stage = 13;
        await fill(['input[autocomplete="cc-number"]', 'input[name="cardNumber"]', 'input[name="cardnumber"]'], '4242424242424242');
        stage = 14;
        await fill(['input[autocomplete="cc-exp"]', 'input[name="cardExpiry"]', 'input[name="exp-date"]'], '1234');
        stage = 15;
        await fill(['input[autocomplete="cc-csc"]', 'input[name="cardCvc"]', 'input[name="cvc"]'], '123');
        stage = 19;
        await fill(['input[autocomplete="cc-name"]', 'input[name="billingName"]'], 'Presto Synthetic', false);
        stage = 20;
        await fill(['input[autocomplete="postal-code"]', 'input[name="postalCode"]'], '10001', false);
        stage = 21;
        let button;
        for (const frame of page.frames()) {
            const candidates = frame.getByRole('button', { name: /subscribe|pay|start subscription|suscribirse|pagar/i });
            for (let i = 0; i < await candidates.count(); i++) {
                const candidate = candidates.nth(i);
                const label = (await candidate.innerText()).trim();
                if (await candidate.isVisible() && !/link|sign in|log in/i.test(label)) {
                    button = candidate;
                    break;
                }
            }
            if (button) break;
        }
        if (!button) return stage;
        stage = 22;
        await button.click({ timeout: 15000 });
        const deadline = Date.now() + 45000;
        let unknownAlert = false;
        do {
            await page.waitForTimeout(1000);
            if (!page.url().startsWith('https://checkout.stripe.com/')) return 0;
            for (const frame of page.frames()) {
                if (/captcha|challenge/i.test(frame.url())) return 23;
                if (await frame.locator('input:invalid:visible').count()) return 24;
                const alerts = frame.getByRole('alert');
                for (let i = 0; i < await alerts.count(); i++) {
                    const alert = alerts.nth(i);
                    if (!await alert.isVisible()) continue;
                    const message = (await alert.innerText()).toLowerCase();
                    if (!message) continue;
                    if (/email|e-mail/.test(message)) return 26;
                    if (/card|cvc|security code|expir/.test(message)) return 27;
                    if (/address|postal|zip|country/.test(message)) return 28;
                    if (/declin|payment|try again/.test(message)) return 29;
                    unknownAlert = true;
                }
            }
        } while (Date.now() < deadline);
        return unknownAlert ? 25 : 22;
    } catch {
        return stage;
    } finally {
        if (browser) await browser.close().catch(() => {});
    }
}

main().then(code => { process.exitCode = code; }).catch(() => { process.exitCode = 18; });
