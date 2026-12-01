<script setup lang="ts">
import { ImageOff, LoaderCircle } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { Badge } from '@/components/ui/badge';
import type { BadgeVariants } from '@/components/ui/badge';
import { Skeleton } from '@/components/ui/skeleton';
import type { GenerationListItem } from '@/types';

const props = defineProps<{
    generation: GenerationListItem;
}>();

const inFlight = computed(
    () =>
        props.generation.status === 'queued' ||
        props.generation.status === 'processing',
);

const badgeVariant = computed<BadgeVariants['variant']>(() => {
    switch (props.generation.status) {
        case 'succeeded':
            return 'default';
        case 'failed':
            return 'destructive';
        default:
            return 'secondary';
    }
});

const createdAt = computed(() =>
    new Date(props.generation.createdAt).toLocaleString(),
);
const completedAt = computed(() =>
    props.generation.completedAt
        ? new Date(props.generation.completedAt).toLocaleString()
        : null,
);

// The signed URL can expire while the page is open (polling has stopped by then),
// so a failed load switches the card to the expired placeholder.
const imageFailed = ref(false);
watch(
    () => props.generation.imageUrl,
    () => (imageFailed.value = false),
);
const showImage = computed(
    () => props.generation.imageUrl !== null && !imageFailed.value,
);
const imageExpired = computed(
    () => props.generation.imageExpired || imageFailed.value,
);
</script>

<template>
    <li class="flex flex-col gap-4 rounded-lg border p-4 sm:flex-row">
        <div
            class="size-40 shrink-0 overflow-hidden rounded-md border bg-muted"
        >
            <a
                v-if="showImage && generation.imageUrl"
                :href="generation.imageUrl"
                target="_blank"
                rel="noopener noreferrer"
                class="block size-full"
            >
                <img
                    :src="generation.imageUrl"
                    :alt="generation.prompt"
                    class="size-full object-cover"
                    loading="lazy"
                    @error="imageFailed = true"
                />
            </a>
            <Skeleton v-else-if="inFlight" class="size-full rounded-none" />
            <div
                v-else
                class="flex size-full flex-col items-center justify-center gap-2 p-2 text-center text-xs text-muted-foreground"
            >
                <ImageOff class="size-5" aria-hidden="true" />
                <span>{{ imageExpired ? 'Image expired' : 'No image' }}</span>
            </div>
        </div>

        <div class="min-w-0 flex-1 space-y-2">
            <div class="flex flex-wrap items-center gap-2">
                <Badge :variant="badgeVariant" class="capitalize">
                    <LoaderCircle
                        v-if="inFlight"
                        class="animate-spin"
                        aria-hidden="true"
                    />
                    {{ generation.status }}
                </Badge>
                <span
                    v-if="generation.statusDetail"
                    class="text-xs text-muted-foreground"
                >
                    {{ generation.statusDetail }}
                </span>
            </div>

            <p class="text-sm break-words">{{ generation.prompt }}</p>

            <p class="text-xs text-muted-foreground">
                {{ generation.size }} · {{ generation.quality }} ·
                <time :datetime="generation.createdAt">{{ createdAt }}</time>
                <template v-if="completedAt">
                    · finished
                    <time :datetime="generation.completedAt ?? undefined">{{
                        completedAt
                    }}</time>
                </template>
                <template v-if="generation.referenceImages.length > 0">
                    · {{ generation.referenceImages.length }} reference
                    {{
                        generation.referenceImages.length === 1
                            ? 'image'
                            : 'images'
                    }}
                </template>
            </p>

            <p class="text-xs text-muted-foreground">
                Estimated up to
                <span :title="`$${generation.estimatedCost.exact}`">{{
                    generation.estimatedCost.formatted
                }}</span>
                <template v-if="generation.actualCost">
                    ·
                    <span
                        v-if="generation.status === 'succeeded'"
                        class="font-medium text-foreground"
                    >
                        Charged
                        <span :title="`$${generation.actualCost.exact}`">{{
                            generation.actualCost.formatted
                        }}</span>
                    </span>
                    <span v-else class="font-medium text-foreground"
                        >Not charged</span
                    >
                </template>
            </p>

            <p
                v-if="generation.errorMessage"
                class="text-sm text-red-600 dark:text-red-500"
            >
                {{ generation.errorMessage }}
            </p>
        </div>
    </li>
</template>
