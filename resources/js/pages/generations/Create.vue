<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Plus, X } from '@lucide/vue';
import { useDebounceFn } from '@vueuse/core';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import CreditBalance from '@/components/CreditBalance.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { isLessThan } from '@/lib/money';
import { create, store } from '@/routes/generations';
import type { Amount, GenerationEstimate, GenerationOptions } from '@/types';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Generate', href: create() }],
    },
});

const props = defineProps<{
    options: GenerationOptions;
    estimate: GenerationEstimate | null;
    activeCount: number;
    activeLimit: number;
    balance: Amount;
}>();

const form = useForm({
    prompt: '',
    size: '1024x1024',
    quality: 'medium',
    reference_images: [] as string[],
});

// Unicode code points of the trimmed prompt, as the server counts them (mb_strlen).
const characters = computed(() => [...form.prompt.trim()].length);
const filledReferences = computed(() =>
    form.reference_images.map((url) => url.trim()).filter((url) => url !== ''),
);

const referencePlaceholder = 'https://example.com/image.png';

const refreshing = ref(false);

// A refresh that comes due at the wrong moment is dropped:
// - while the form is being sent, because a new visit would cancel the submission;
// - once the page is gone, because router.reload() targets whatever page is current —
//   form.reset() after a submit would otherwise refresh the history page and put the
//   estimate query into its URL.
let mounted = true;
onBeforeUnmount(() => (mounted = false));

// The price is computed only on the server; the page asks for a new one when inputs change.
const refreshEstimate = useDebounceFn(() => {
    if (!mounted || form.processing) {
        return;
    }

    router.reload({
        // The balance and the unfinished count change while the page is open (a hold
        // released, a generation finished); the submit button depends on both.
        only: ['estimate', 'balance', 'activeCount'],
        data: {
            size: form.size,
            quality: form.quality,
            // Capped so an over-long prompt still gets a price; submitting reports the length error.
            characters: Math.min(
                characters.value,
                props.options.maxPromptLength,
            ),
            references: filledReferences.value.length,
        },
        onStart: () => (refreshing.value = true),
        onFinish: () => (refreshing.value = false),
    });
}, 300);

watch(
    [
        () => form.size,
        () => form.quality,
        characters,
        () => filledReferences.value.length,
    ],
    refreshEstimate,
);

const atLimit = computed(() => props.activeCount >= props.activeLimit);
// A hint only: the server checks the balance under a lock and is the authority.
const notEnoughCredits = computed(
    () =>
        props.estimate !== null &&
        isLessThan(props.balance, props.estimate.max),
);
// After buying credits, a "Not enough credits" error from the last submission no
// longer applies. Any other prompt error (length, limit, prices) stays.
function clearCreditsError(): void {
    if (form.errors.prompt?.startsWith('Not enough credits')) {
        form.clearErrors('prompt');
    }
}

const canSubmit = computed(
    () =>
        props.estimate !== null &&
        !atLimit.value &&
        !notEnoughCredits.value &&
        !form.processing,
);

const referenceError = (index: number): string | undefined =>
    (form.errors as Record<string, string | undefined>)[
        `reference_images.${index}`
    ];

function addReference(): void {
    if (form.reference_images.length < props.options.maxReferenceImages) {
        form.reference_images.push('');
    }
}

function removeReference(index: number): void {
    form.reference_images.splice(index, 1);
}

function submit(): void {
    let sent = false;

    form.transform((data) => ({
        ...data,
        reference_images: filledReferences.value,
    })).submit(store(), {
        onSuccess: () => {
            sent = true;
            form.reset();
        },
        // Rejected or not delivered (validation error, 419, 500, network): a refresh
        // skipped while sending must still price the inputs the form shows.
        onFinish: () => {
            if (!sent) {
                refreshEstimate();
            }
        },
    });
}
</script>

<template>
    <Head title="Generate" />

    <div class="flex max-w-3xl flex-1 flex-col gap-6 p-4">
        <Heading
            title="Generate an image"
            description="Describe the image you want. You pay Pixelforge's exact cost plus 25%."
        />

        <CreditBalance :balance="balance" @purchased="clearCreditsError" />

        <form class="space-y-6" @submit.prevent="submit">
            <div class="grid gap-2">
                <div class="flex items-baseline justify-between">
                    <Label for="prompt">Prompt</Label>
                    <span
                        class="text-xs text-muted-foreground tabular-nums"
                        :class="{
                            'text-red-600 dark:text-red-500':
                                characters > options.maxPromptLength,
                        }"
                    >
                        {{ characters }} / {{ options.maxPromptLength }}
                    </span>
                </div>
                <textarea
                    id="prompt"
                    v-model="form.prompt"
                    rows="5"
                    required
                    placeholder="A lighthouse at dawn, watercolor"
                    class="w-full min-w-0 rounded-md border border-input bg-transparent px-3 py-2 text-base shadow-xs transition-[color,box-shadow] outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 md:text-sm dark:bg-input/30"
                    :aria-invalid="form.errors.prompt ? true : undefined"
                />
                <InputError :message="form.errors.prompt" />
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <div class="grid gap-2">
                    <Label for="size">Size</Label>
                    <Select v-model="form.size">
                        <SelectTrigger id="size" class="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="size in options.sizes"
                                :key="size"
                                :value="size"
                            >
                                {{ size }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <InputError :message="form.errors.size" />
                </div>

                <div class="grid gap-2">
                    <Label for="quality">Quality</Label>
                    <Select v-model="form.quality">
                        <SelectTrigger id="quality" class="w-full capitalize">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="quality in options.qualities"
                                :key="quality"
                                :value="quality"
                                class="capitalize"
                            >
                                {{ quality }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <InputError :message="form.errors.quality" />
                </div>
            </div>

            <div class="grid gap-2">
                <Label>Reference images (optional)</Label>
                <p class="text-xs text-muted-foreground">
                    Image URLs. Each one adds 765 input tokens to the cost.
                </p>
                <div
                    v-for="(_url, position) in form.reference_images"
                    :key="position"
                    class="grid gap-1"
                >
                    <div class="flex gap-2">
                        <Input
                            v-model="form.reference_images[position]"
                            type="url"
                            :aria-label="`Reference image URL ${position + 1}`"
                            :placeholder="referencePlaceholder"
                        />
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            :aria-label="`Remove reference image ${position + 1}`"
                            @click="removeReference(position)"
                        >
                            <X class="size-4" />
                        </Button>
                    </div>
                    <InputError :message="referenceError(position)" />
                </div>
                <InputError :message="form.errors.reference_images" />
                <div>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        :disabled="
                            form.reference_images.length >=
                            options.maxReferenceImages
                        "
                        @click="addReference"
                    >
                        <Plus class="size-4" />
                        Add reference image
                    </Button>
                </div>
            </div>

            <div
                class="rounded-lg border p-4 transition-opacity"
                :class="{ 'opacity-50': refreshing }"
                aria-live="polite"
            >
                <template v-if="estimate">
                    <p class="text-lg font-semibold">
                        Up to
                        <span :title="`$${estimate.max.exact}`">{{
                            estimate.max.formatted
                        }}</span>
                    </p>
                    <p class="text-sm text-muted-foreground">
                        usually from
                        <span :title="`$${estimate.min.exact}`">{{
                            estimate.min.formatted
                        }}</span>
                        · the exact amount is known once the image is ready
                    </p>
                </template>
                <p v-else class="text-sm font-medium">
                    Price unavailable — try again shortly
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-4">
                <Button type="submit" :disabled="!canSubmit">Generate</Button>
                <p v-if="atLimit" class="text-sm text-muted-foreground">
                    You have {{ activeLimit }} generations in progress — wait
                    for one to finish
                </p>
                <p
                    v-else-if="
                        notEnoughCredits && estimate && !form.errors.prompt
                    "
                    class="text-sm text-muted-foreground"
                >
                    Not enough credits — this needs up to
                    {{ estimate.max.formatted }}
                </p>
            </div>
        </form>
    </div>
</template>
