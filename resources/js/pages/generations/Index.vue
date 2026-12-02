<script setup lang="ts">
import { Head, Link, usePoll } from '@inertiajs/vue3';
import { watch } from 'vue';
import CreditBalance from '@/components/CreditBalance.vue';
import GenerationCard from '@/components/GenerationCard.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { create, index } from '@/routes/generations';
import type { Amount, GenerationListItem, Paginated } from '@/types';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'History', href: index() }],
    },
});

const props = defineProps<{
    generations: Paginated<GenerationListItem>;
    hasActive: boolean;
    balance: Amount;
}>();

// While anything is unfinished, refresh the cards (and the balance, which changes as
// holds are released and charges land) 2 seconds after each answer
// ('rest' never stacks requests when a reload is slow); the server decides when
// to stop by returning hasActive: false.
const { start, stop } = usePoll(
    2000,
    { only: ['generations', 'hasActive', 'balance'] },
    { autoStart: false, mode: 'rest' },
);

watch(
    () => props.hasActive,
    (active) => (active ? start() : stop()),
    { immediate: true },
);
</script>

<template>
    <Head title="History" />

    <div class="flex max-w-3xl flex-1 flex-col gap-6 p-4">
        <Heading title="History" description="Your generations, newest first" />

        <CreditBalance :balance="balance" />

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
            <GenerationCard
                v-for="generation in generations.data"
                :key="generation.id"
                :generation="generation"
            />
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
