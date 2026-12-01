import { usePage } from '@inertiajs/vue3';
import { ChartColumn, History, ImagePlus } from '@lucide/vue';
import { computed } from 'vue';
import type { ComputedRef } from 'vue';
import { index as adminReport } from '@/routes/admin/report';
import {
    create as createGeneration,
    index as generationHistory,
} from '@/routes/generations';
import type { NavItem } from '@/types';

// The main navigation shared by the sidebar and the header layout. The Report
// link is shown only to admins; the server still guards the route itself.
export function useMainNavItems(): ComputedRef<NavItem[]> {
    const page = usePage();

    return computed(() => [
        { title: 'Generate', href: createGeneration(), icon: ImagePlus },
        { title: 'History', href: generationHistory(), icon: History },
        ...(page.props.auth.can.viewAdminReport
            ? [{ title: 'Report', href: adminReport(), icon: ChartColumn }]
            : []),
    ]);
}
