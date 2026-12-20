import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

export async function launchHeadlessChrome(chromium) {
    const config = fileURLToPath(new URL('./headless-chrome-config.php', import.meta.url));
    const result = spawnSync('php', [config, chromium.executablePath()], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'] });
    if (result.error) {
        throw result.error;
    }
    if (result.status !== 0) {
        process.exit(result.status ?? 1);
    }
    const { executablePath, args, tmpdir } = JSON.parse(result.stdout);
    return chromium.launch({ executablePath, args, headless: true, env: { ...process.env, TMPDIR: tmpdir } });
}
