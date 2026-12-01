<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import { create } from '@/routes/generations';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Generate',
                href: create(),
            },
        ],
    },
});
</script>

<template>
    <Head title="Generate" />

    <!-- Placeholder: the generate form and price preview arrive in Phase 2. -->
    <div class="flex flex-1 flex-col gap-4 p-4">
        <Heading
            title="Generate an image"
            description="Image generation is coming soon."
        />
    </div>
</template>
