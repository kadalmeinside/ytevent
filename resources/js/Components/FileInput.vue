<script setup>
import { ref, computed, watch, onUnmounted } from 'vue';
import DocumentViewerModal from '@/Components/DocumentViewerModal.vue';
import { compressImage } from '@/Utils/imageCompressor';

const props = defineProps({
    modelValue: {
        type: [File, Object, null],
        default: null,
    },
    accept: {
        type: String,
        default: '*/*',
    },
    maxSizeMb: {
        type: Number,
        default: 2,
    },
    label: {
        type: String,
        default: 'Pilih Berkas',
    },
    hint: {
        type: String,
        default: '',
    },
    error: {
        type: String,
        default: '',
    },
    previewUrl: {
        type: String,
        default: '',
    },
    compact: {
        type: Boolean,
        default: false,
    },
    disabled: {
        type: Boolean,
        default: false,
    },
    compress: {
        type: Boolean,
        default: true,
    },
    required: {
        type: Boolean,
        default: false,
    },
});

const emit = defineEmits(['update:modelValue', 'change']);

const fileInput = ref(null);
const isDragging = ref(false);
const isProcessing = ref(false);
const isPreviewOpen = ref(false);
const internalError = ref('');
const objectUrl = ref('');
const compressionNote = ref('');

const selectedFile = computed(() => props.modelValue);

const hasCustomLabel = computed(() => {
    const raw = String(props.label || '').trim();
    return raw !== '' && raw !== 'Pilih Berkas';
});

const isRequiredField = computed(() => {
    if (props.required) return true;
    return String(props.label || '').trim().endsWith('*');
});

const isOptionalField = computed(() => {
    return !isRequiredField.value && /opsional/i.test(String(props.label || ''));
});

const cleanLabelText = computed(() => {
    return String(props.label || '').replace(/\s*\*\s*$/, '').trim();
});

const formatBytes = (bytes) => {
    if (!bytes) return '';
    if (bytes < 1024 * 1024) {
        return `${(bytes / 1024).toFixed(1)} KB`;
    }
    return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
};

const revokeObjectUrl = () => {
    if (objectUrl.value) {
        URL.revokeObjectURL(objectUrl.value);
        objectUrl.value = '';
    }
};

watch(
    selectedFile,
    (file) => {
        revokeObjectUrl();
        if (file instanceof File) {
            objectUrl.value = URL.createObjectURL(file);
        } else {
            compressionNote.value = '';
        }
    },
    { immediate: true }
);

onUnmounted(() => {
    revokeObjectUrl();
});

const displayFileName = computed(() => {
    if (selectedFile.value instanceof File) {
        return selectedFile.value.name;
    }
    if (props.previewUrl) {
        const parts = props.previewUrl.split('/');
        return parts[parts.length - 1] || 'Berkas Terunggah';
    }
    return '';
});

const displayFileSize = computed(() => {
    if (selectedFile.value instanceof File) {
        return formatBytes(selectedFile.value.size);
    }
    return '';
});

const isImage = computed(() => {
    if (selectedFile.value instanceof File) {
        return selectedFile.value.type.startsWith('image/');
    }
    if (props.previewUrl) {
        return /\.(jpg|jpeg|png|webp|gif|svg)(\?|$)/i.test(props.previewUrl);
    }
    return false;
});

const isPdf = computed(() => {
    if (selectedFile.value instanceof File) {
        return selectedFile.value.type === 'application/pdf' || selectedFile.value.name.toLowerCase().endsWith('.pdf');
    }
    if (props.previewUrl) {
        return /\.pdf(\?|$)/i.test(props.previewUrl);
    }
    return false;
});

const selectedFileSizeBytes = computed(() => {
    return typeof File !== 'undefined' && selectedFile.value instanceof File ? selectedFile.value.size : 0;
});

const localPreview = computed(() => {
    if (selectedFile.value instanceof File) {
        return objectUrl.value;
    }
    return props.previewUrl || '';
});

const openPicker = () => {
    if (props.disabled || isProcessing.value) return;
    fileInput.value?.click();
};

const openPreviewModal = (e) => {
    e?.stopPropagation();
    if (!localPreview.value) return;
    isPreviewOpen.value = true;
};

const handleFileSelect = async (rawFile) => {
    internalError.value = '';
    compressionNote.value = '';
    if (!rawFile) return;

    isProcessing.value = true;
    try {
        let processedFile = rawFile;

        if (props.compress && rawFile.type.startsWith('image/') && rawFile.type !== 'image/svg+xml') {
            const result = await compressImage(rawFile, {
                maxDimension: 1600,
                quality: 0.82,
                thresholdBytes: 500 * 1024,
            });
            processedFile = result.file;
            if (result.wasCompressed) {
                compressionNote.value = `Dioptimalkan dari ${formatBytes(result.originalSize)}`;
            }
        }

        if (props.maxSizeMb && processedFile.size > props.maxSizeMb * 1024 * 1024) {
            internalError.value = `Ukuran berkas (${formatBytes(processedFile.size)}) melebihi batas maksimal ${props.maxSizeMb} MB.`;
            if (fileInput.value) {
                fileInput.value.value = '';
            }
            return;
        }

        emit('update:modelValue', processedFile);
        emit('change', processedFile);
    } finally {
        isProcessing.value = false;
    }
};

const onInputChange = (event) => {
    const file = event.target.files?.[0] || null;
    handleFileSelect(file);
};

const onDrop = (event) => {
    isDragging.value = false;
    if (props.disabled || isProcessing.value) return;
    const file = event.dataTransfer?.files?.[0] || null;
    handleFileSelect(file);
};

const clearFile = (e) => {
    e?.stopPropagation();
    if (fileInput.value) {
        fileInput.value.value = '';
    }
    compressionNote.value = '';
    emit('update:modelValue', null);
    emit('change', null);
    internalError.value = '';
};
</script>

<template>
    <div class="w-full">
        <!-- Hidden Native File Input -->
        <input
            ref="fileInput"
            type="file"
            :accept="accept"
            :disabled="disabled || isProcessing"
            class="hidden"
            @change="onInputChange"
        />

        <!-- COMPACT MODE: Inline Button + File Pill -->
        <div v-if="compact" class="flex flex-wrap items-center gap-2.5">
            <button
                type="button"
                :disabled="disabled || isProcessing"
                class="btn-sm-secondary flex items-center gap-1.5"
                @click="openPicker"
            >
                <svg v-if="isProcessing" class="w-3.5 h-3.5 text-orange-600 animate-spin" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z" />
                </svg>
                <svg v-else class="w-3.5 h-3.5 text-orange-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                </svg>
                <span>{{ isProcessing ? 'Memproses...' : (displayFileName ? 'Ganti Berkas' : label) }}</span>
            </button>

            <div v-if="displayFileName" class="flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-orange-50/70 border border-orange-200 text-xs text-orange-950 font-medium min-w-0">
                <span class="truncate max-w-[180px]">{{ displayFileName }}</span>
                <span v-if="displayFileSize" class="text-[10px] text-slate-500 font-mono">({{ displayFileSize }})</span>
                <button
                    v-if="localPreview"
                    type="button"
                    class="text-orange-700 hover:text-orange-900 ml-1 p-0.5 rounded transition-colors inline-flex items-center"
                    title="Pratinjau berkas"
                    @click="openPreviewModal"
                >
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                    </svg>
                </button>
                <button
                    v-if="!disabled"
                    type="button"
                    class="text-slate-400 hover:text-rose-600 ml-1 p-0.5 rounded transition-colors"
                    title="Hapus berkas"
                    @click="clearFile"
                >
                    <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>
            <span v-else class="text-xs text-slate-400 italic">Belum ada berkas dipilih</span>
        </div>

        <!-- FULL DROPZONE MODE: Label Header + Rich Frosted Glass Card -->
        <template v-else>
            <div v-if="hasCustomLabel" class="flex items-center justify-between gap-2 mb-1.5">
                <label
                    class="block text-xs font-bold text-slate-800 cursor-pointer"
                    @click="openPicker"
                >
                    <span>{{ cleanLabelText }}</span>
                    <span v-if="isRequiredField" class="text-rose-600 ml-0.5">*</span>
                </label>

                <span
                    v-if="displayFileName"
                    class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-800 border border-emerald-200 shrink-0"
                >
                    <svg class="w-2.5 h-2.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7" />
                    </svg>
                    <span>Siap</span>
                </span>
                <span
                    v-else-if="isRequiredField"
                    class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-orange-50 text-orange-800 border border-orange-200 shrink-0"
                >
                    Wajib
                </span>
                <span
                    v-else-if="isOptionalField"
                    class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-semibold bg-slate-100 text-slate-600 border border-slate-200 shrink-0"
                >
                    Opsional
                </span>
            </div>

            <div
                class="relative rounded-2xl border-2 border-dashed transition-all duration-150 cursor-pointer overflow-hidden p-4 sm:p-5 flex flex-col items-center justify-center text-center group"
                :class="[
                    error || internalError
                        ? 'border-rose-400 bg-rose-50/40'
                        : isDragging
                        ? 'border-orange-500 bg-orange-50/80 shadow-md ring-4 ring-orange-500/10'
                        : displayFileName
                        ? 'border-emerald-500 bg-gradient-to-br from-white/95 to-emerald-50/40 shadow-sm'
                        : 'border-slate-300 hover:border-orange-500 bg-white/70 hover:bg-orange-50/30'
                ]"
                @click="openPicker"
                @dragover.prevent="isDragging = true"
                @dragleave.prevent="isDragging = false"
                @drop.prevent="onDrop"
            >
                <!-- PROCESSING STATE (Client-Side Optimization) -->
                <div v-if="isProcessing" class="py-3 flex flex-col items-center gap-2 text-xs text-orange-800 font-semibold">
                    <svg class="w-6 h-6 text-orange-600 animate-spin" fill="none" viewBox="0 0 24 24">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z" />
                    </svg>
                    <span>Memproses &amp; mengoptimalkan berkas di perangkat...</span>
                </div>

                <!-- FILE SELECTED STATE -->
                <div v-else-if="displayFileName" class="w-full flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-left">
                    <div class="flex items-center gap-3 min-w-0">
                        <!-- Thumbnail preview if image -->
                        <button
                            v-if="isImage && localPreview"
                            type="button"
                            class="w-12 h-12 rounded-xl border border-slate-200 bg-white overflow-hidden shadow-sm shrink-0 flex items-center justify-center hover:ring-2 hover:ring-orange-400 transition"
                            title="Klik untuk pratinjau gambar"
                            @click="openPreviewModal"
                        >
                            <img :src="localPreview" alt="Pratinjau" class="w-full h-full object-cover" />
                        </button>
                        <!-- Icon if PDF -->
                        <button
                            v-else-if="isPdf && localPreview"
                            type="button"
                            class="w-12 h-12 rounded-xl bg-rose-50 text-rose-700 flex flex-col items-center justify-center shrink-0 border border-rose-200 hover:bg-rose-100 transition"
                            title="Klik untuk pratinjau PDF"
                            @click="openPreviewModal"
                        >
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z" />
                            </svg>
                            <span class="text-[9px] font-black tracking-wider">PDF</span>
                        </button>
                        <!-- Generic document icon -->
                        <div
                            v-else
                            class="w-12 h-12 rounded-xl bg-orange-100 text-orange-700 flex items-center justify-center shrink-0 border border-orange-200"
                        >
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                            </svg>
                        </div>

                        <div class="min-w-0">
                            <p class="text-xs sm:text-sm font-bold text-slate-900 truncate">{{ displayFileName }}</p>
                            <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[11px] text-slate-500 mt-0.5">
                                <span v-if="displayFileSize" class="font-mono tabular-data font-medium text-slate-700">{{ displayFileSize }}</span>
                                <span v-if="compressionNote" class="text-emerald-700 font-medium">&bull; {{ compressionNote }}</span>
                                <span class="text-emerald-700 font-semibold flex items-center gap-1">
                                    <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7" />
                                    </svg>
                                    <span>Tersimpan di perangkat</span>
                                </span>
                            </div>
                        </div>
                    </div>

                    <!-- Action Buttons -->
                    <div class="flex items-center gap-1.5 shrink-0" @click.stop>
                        <button
                            v-if="localPreview"
                            type="button"
                            class="btn-sm-pitch text-xs flex items-center gap-1.5 shadow-sm"
                            title="Pratinjau berkas di modal"
                            @click="openPreviewModal"
                        >
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                            </svg>
                            <span>Pratinjau</span>
                        </button>
                        <button
                            v-if="!disabled"
                            type="button"
                            class="btn-sm-secondary text-xs"
                            @click="openPicker"
                        >
                            Ganti
                        </button>
                        <button
                            v-if="!disabled"
                            type="button"
                            class="btn-sm-danger p-1.5"
                            title="Hapus berkas"
                            @click="clearFile"
                        >
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                            </svg>
                        </button>
                    </div>
                </div>

                <!-- EMPTY UPLOAD PROMPT STATE -->
                <div v-else class="space-y-2 py-1">
                    <div class="w-10 h-10 rounded-xl bg-orange-50 border border-orange-200 text-orange-600 flex items-center justify-center mx-auto shadow-sm group-hover:scale-105 group-hover:bg-orange-100 transition-all">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                        </svg>
                    </div>

                    <div>
                        <p class="text-xs sm:text-sm font-bold text-slate-800">
                            <span class="text-orange-600 underline underline-offset-2">Klik untuk memilih berkas</span>
                            <span class="text-slate-600 font-normal hidden sm:inline"> atau seret ke sini</span>
                        </p>
                        <p v-if="hint" class="text-[11px] text-slate-500 mt-0.5">
                            {{ hint }}
                        </p>
                        <p v-else class="text-[11px] text-slate-400 mt-0.5">
                            Maksimal {{ maxSizeMb }} MB (Format: JPG, PNG, atau PDF)
                        </p>
                    </div>
                </div>
            </div>
        </template>

        <!-- Error Message Display -->
        <p v-if="internalError || error" class="mt-1.5 text-xs text-rose-600 font-medium flex items-center gap-1">
            <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
            </svg>
            <span>{{ internalError || error }}</span>
        </p>

        <!-- In-Modal Preview for both Images and PDFs -->
        <Teleport to="body">
            <DocumentViewerModal
                :is-open="isPreviewOpen"
                :title="hasCustomLabel ? cleanLabelText : (displayFileName || 'Pratinjau Berkas')"
                :subtitle="compressionNote || (isPdf ? 'Dokumen PDF' : 'Pratinjau Gambar')"
                :file-url="localPreview"
                :is-pdf="isPdf"
                :original-name="displayFileName"
                :file-size="selectedFileSizeBytes"
                @close="isPreviewOpen = false"
            />
        </Teleport>
    </div>
</template>
