import { execFileSync } from 'node:child_process';
import { appEnv } from './app-env';

/** Every run starts from a fresh demo yard, dated today. */
export default function resetDemoYard(): void {
    execFileSync('php', ['artisan', 'yardrunner:demo:reset', '--force'], {
        stdio: 'inherit',
        env: { ...process.env, ...appEnv },
    });
}
