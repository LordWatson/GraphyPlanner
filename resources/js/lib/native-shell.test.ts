import { afterEach, describe, expect, it, vi } from 'vitest';
import { openInApp } from '@/lib/native-shell';

describe('openInApp', () => {
    const assign = vi.fn();

    afterEach(() => {
        assign.mockClear();
        vi.unstubAllGlobals();
    });

    function stubLocation(): void {
        vi.stubGlobal('location', { origin: 'https://app.test', assign });
    }

    it('opens the path of a link on the origin the shell is on', () => {
        stubLocation();

        openInApp('https://app.test/posts/30/edit?tab=media#top');
        expect(assign).toHaveBeenLastCalledWith('/posts/30/edit?tab=media#top');

        // A different hostname (a worker's APP_URL) still lands on the page, never off-site.
        openInApp('http://other.example/posts/30/edit');
        expect(assign).toHaveBeenLastCalledWith('/posts/30/edit');
    });

    it('ignores anything that is not a link', () => {
        stubLocation();

        openInApp(undefined);
        openInApp('');
        openInApp(42);

        expect(assign).not.toHaveBeenCalled();
    });
});
