import { execFileSync } from 'node:child_process';
import { existsSync, mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';

export function wordpressBrowserRoot() {
    const root = process.env.WORDPRESS_ROOT || path.join(process.env.RUNNER_TEMP || '.', 'wordpress');
    if (process.env.WORDPRESS_ROOT || existsSync(path.join(root, 'wp-includes/assets/script-loader-packages.php'))) {
        return root;
    }
    // Standalone Cook browser runs install Playwright, but not WordPress core.
    const work = mkdtempSync(path.join(tmpdir(), 'blocks-engine-wordpress-'));
    process.once('exit', () => rmSync(work, { recursive: true, force: true }));
    const archive = path.join(work, 'wordpress.tar.gz');
    execFileSync('curl', ['-fsSL', '--max-time', '120', '-o', archive, 'https://wordpress.org/wordpress-7.0.4.tar.gz']);
    execFileSync('tar', ['-xzf', archive, '-C', work]);
    return path.join(work, 'wordpress');
}
