import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { watchEffect } from 'vue';

/** Puts the ISP's accent colour on <html> so the CSS variables switch (see resources/css/app.css). */
export function useBranding() {
    const page = usePage<SharedData>();
    watchEffect(() => {
        const accent = page.props.branding?.accent;
        if (accent && typeof document !== 'undefined') {
            document.documentElement.dataset.accent = accent;
        }
    });
    return page.props.branding;
}
