<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { create, index } from '@/routes/generations';
import type { GenerationListItem, Paginated } from '@/types';

// Minimal history for Phase 2; status detail, images, and live updates arrive in Phase 4.
defineOptions({
    layout: {
        breadcrumbs: [{ title: 'History', href: index() }],
    },
});

defineProps<{
    generations: Paginated<GenerationListItem>;
}>();
</script>

<template>
    <Head title="History" />

    <div class="flex max-w-3xl flex-1 flex-col gap-6 p-4">
        <Heading title="History" description="Your generations, newest first" />

        <div
            v-if="generations.data.length === 0"
            class="rounded-lg border p-8 text-center"
        >
            <p class="text-sm text-muted-foreground">No generations yet.</p>
            <Button as-child class="mt-4">
                <Link :href="create()">Generate an image</Link>
            </Button>
        </div>

        <ul v-else class="space-y-3">
            <li
                v-for="generation in generations.data"
                :key="generation.id"
                class="space-y-2 rounded-lg border p-4"
            >
                <div class="flex items-center justify-between gap-4">
                    <Badge
                        :variant="
                            generation.status === 'failed'
                                ? 'destructive'
                                : 'secondary'
                        "
                        class="capitalize"
                    >
                        {{ generation.status }}
                    </Badge>
                    <span class="text-xs text-muted-foreground">
                        {{ generation.size }} · {{ generation.quality }}
                    </span>
                </div>
                <p class="text-sm">{{ generation.prompt }}</p>
                <p class="text-xs text-muted-foreground">
                    Estimated up to
                    <span :title="`$${generation.estimatedCost.exact}`">{{
                        generation.estimatedCost.formatted
                    }}</span>
                </p>
                <p
                    v-if="generation.errorMessage"
                    class="text-sm text-red-600 dark:text-red-500"
                >
                    {{ generation.errorMessage }}
                </p>
            </li>
        </ul>

        <nav
            v-if="generations.last_page > 1"
            class="flex justify-between"
            aria-label="Pagination"
        >
            <Button
                v-if="generations.prev_page_url"
                variant="outline"
                size="sm"
                as-child
            >
                <Link :href="generations.prev_page_url">Newer</Link>
            </Button>
            <span v-else />
            <Button
                v-if="generations.next_page_url"
                variant="outline"
                size="sm"
                as-child
            >
                <Link :href="generations.next_page_url">Older</Link>
            </Button>
        </nav>
    </div>
</template>
