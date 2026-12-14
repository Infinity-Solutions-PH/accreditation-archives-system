<script setup>
    import { ref, computed, watch } from 'vue';
    import { Link, router } from '@inertiajs/vue3';
    import AppLayout from '@shared/Layouts/App.vue';
    import FileViewerModal from '@/components/FileViewerModal.vue';

    defineOptions({
        layout: AppLayout
    });

    const props = defineProps({
        areas: Array,
        event: Object,
        searchFiles: {
            type: Array,
            default: () => []
        },
        filters: {
            type: Object,
            default: () => ({ search: '', type: 'All' })
        }
    });

    const search = ref(props.filters?.search || '');
    const fileType = ref(props.filters?.type || 'All');
    const viewMode = ref(new URLSearchParams(window.location.search).get('view') || 'grid');
    const isSearching = ref(false);

    const applySearch = () => {
        router.get(route('areas', { event: props.event.slug }), {
            search: search.value || undefined,
            type: fileType.value !== 'All' ? fileType.value : undefined,
            view: viewMode.value !== 'grid' ? viewMode.value : undefined,
        }, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onStart: () => { isSearching.value = true; },
            onFinish: () => { isSearching.value = false; }
        });
    };

    let searchTimeout = null;
    watch(search, () => {
        if (searchTimeout) clearTimeout(searchTimeout);
        searchTimeout = setTimeout(applySearch, 400);
    });

    const onTypeChange = () => {
        applySearch();
    };

    const clearFilters = () => {
        if (searchTimeout) clearTimeout(searchTimeout);
        search.value = '';
        fileType.value = 'All';
        applySearch();
    };

    const hasActiveFilter = computed(() => {
        return Boolean(search.value?.trim()) || (fileType.value && fileType.value !== 'All');
    });

    const filteredAreas = computed(() => {
        const term = (search.value || '').trim().toLowerCase();
        if (!term) return props.areas || [];

        const matchingAreaIdsFromFiles = new Set((props.searchFiles || []).map(f => Number(f.area_id)));
        return (props.areas || []).filter(area => {
            return area.code?.toLowerCase().includes(term)
                || area.name?.toLowerCase().includes(term)
                || matchingAreaIdsFromFiles.has(Number(area.id));
        });
    });

    function getFileIcon(extension) {
        const ext = extension?.toLowerCase();
        if (!ext) return 'insert_drive_file';
        if (ext === 'pdf') return 'picture_as_pdf';
        if (ext === 'doc' || ext === 'docx') return 'description';
        if (ext === 'xls' || ext === 'xlsx') return 'table_chart';
        if (['png', 'jpg', 'jpeg', 'gif'].includes(ext)) return 'image';
        if (['mp4', 'mov', 'webm'].includes(ext)) return 'videocam';
        return 'insert_drive_file';
    }

    const getFolderLocationLabel = (file) => {
        return [file.area_code, file.subfolder, file.parameter, file.parameter_folder]
            .filter(Boolean)
            .join(' › ');
    };

    const getFolderUrl = (file) => {
        if (!file.area_slug) {
            return route('areas', { event: props.event.slug });
        }
        return route('areas.slug', {
            event: props.event.slug,
            area: file.area_slug,
            subfolder: file.subfolder || undefined,
            parameter: file.parameter || undefined,
            parameter_folder: file.parameter_folder || undefined,
        });
    };

    const showFileViewerModal = ref(false);
    const selectedFile = ref(null);
    const selectedFileArea = ref(null);

    const openFileViewerModal = (file) => {
        selectedFile.value = file;
        selectedFileArea.value = (props.areas || []).find(a => Number(a.id) === Number(file.area_id)) || null;
        showFileViewerModal.value = true;
    };

    const closeFileViewerModal = () => {
        showFileViewerModal.value = false;
    };

    const copyPermanentLink = async (file) => {
        const url = route('files.shared', file.uuid);
        try {
            if (navigator.clipboard && window.isSecureContext) {
                await navigator.clipboard.writeText(url);
            } else {
                const textArea = document.createElement('textarea');
                textArea.value = url;
                textArea.style.position = 'fixed';
                textArea.style.left = '-9999px';
                document.body.appendChild(textArea);
                textArea.focus();
                textArea.select();
                document.execCommand('copy');
                document.body.removeChild(textArea);
            }
            if (window.toast) {
                window.toast('Permanent link copied to clipboard!', 'success');
            }
        } catch (err) {
            if (window.toast) {
                window.toast('Failed to copy link.', 'error');
            }
        }
    };
</script>

<template>
    <main class="flex-1 overflow-y-auto scroll-smooth w-full max-w-[1400px] mx-auto px-4 sm:px-6 lg:px-8 py-8">
        <nav aria-label="Breadcrumb" class="flex mb-6">
            <ol class="flex items-center space-x-2">
                <li>
                    <Link :href="$page.props.auth.is_accreditor ? route('accreditor.dashboard') : route('events.index')" class="text-slate-500 dark:text-slate-400 hover:text-primary text-sm font-medium">Events</Link>
                </li>
                <li>
                    <span class="text-slate-400 dark:text-slate-600 text-sm">/</span>
                </li>
                <li>
                    <span class="text-slate-900 dark:text-white text-sm font-semibold">{{ event.title }}</span>
                </li>
            </ol>
        </nav>

        <div class="flex flex-col md:flex-row md:items-start md:justify-between gap-6 mb-8">
            <div class="flex flex-col gap-2 max-w-2xl">
                <h1 class="text-3xl font-black text-slate-900 dark:text-white tracking-tight">{{ event.title }}</h1>
                <p class="text-slate-600 dark:text-slate-400 text-base">
                    Manage and track accreditation documents. Access AACCUP areas and monitor compliance standards.
                </p>
            </div>
        </div>

        <!-- Search & View Toolbar -->
        <div class="bg-surface-light dark:bg-surface-dark p-4 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm mb-6">
            <div class="flex flex-col lg:flex-row gap-4 items-center justify-between">
                <div class="w-full lg:w-96 relative">
                    <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                        <span v-if="!isSearching" class="material-symbols-outlined text-slate-400">search</span>
                        <span v-else class="material-symbols-outlined text-primary animate-spin">progress_activity</span>
                    </div>
                    <input
                        v-model="search"
                        class="block w-full pl-10 pr-8 py-2.5 border border-slate-300 dark:border-slate-600 rounded-lg leading-5 bg-white dark:bg-slate-800 placeholder-slate-500 focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary sm:text-sm text-slate-900 dark:text-white"
                        placeholder="Search areas or files..."
                        type="text"
                    />
                </div>

                <div class="flex flex-wrap items-center gap-2 w-full lg:w-auto justify-end">
                    <button
                        v-if="hasActiveFilter"
                        type="button"
                        @click="clearFilters"
                        class="px-3 py-2 text-xs font-bold text-primary hover:underline"
                    >
                        Clear Search
                    </button>

                    <div class="relative">
                        <select
                            v-model="fileType"
                            @change="onTypeChange"
                            class="appearance-none bg-slate-100 dark:bg-slate-800 pl-3 pr-8 py-2 rounded-lg text-sm font-medium text-slate-700 dark:text-slate-300 border border-transparent dark:border-slate-700 focus:ring-primary focus:border-primary outline-none cursor-pointer"
                        >
                            <option value="All">Type: All</option>
                            <option value="pdf">Type: PDF</option>
                            <option value="mp4">Type: MP4</option>
                        </select>
                        <span class="material-symbols-outlined absolute right-2 top-1/2 -translate-y-1/2 text-slate-500 text-[18px] pointer-events-none">expand_more</span>
                    </div>

                    <div class="w-px h-8 bg-slate-200 dark:bg-slate-700 mx-1 hidden sm:block"></div>

                    <div class="flex items-center bg-slate-100 dark:bg-slate-800 p-1 rounded-lg border border-slate-200 dark:border-slate-700">
                        <button
                            type="button"
                            @click="viewMode = 'grid'"
                            :class="[
                                'p-1.5 rounded-md transition-all flex items-center',
                                viewMode === 'grid'
                                    ? 'bg-white dark:bg-slate-700 text-primary shadow-sm'
                                    : 'text-slate-600 dark:text-slate-400 hover:bg-white/60 dark:hover:bg-slate-700'
                            ]"
                            title="Grid View"
                        >
                            <span class="material-symbols-outlined text-[20px]">grid_view</span>
                        </button>
                        <button
                            type="button"
                            @click="viewMode = 'list'"
                            :class="[
                                'p-1.5 rounded-md transition-all flex items-center',
                                viewMode === 'list'
                                    ? 'bg-white dark:bg-slate-700 text-primary shadow-sm'
                                    : 'text-slate-600 dark:text-slate-400 hover:bg-white/60 dark:hover:bg-slate-700'
                            ]"
                            title="List View"
                        >
                            <span class="material-symbols-outlined text-[20px]">list</span>
                        </button>
                    </div>

                    <button
                        type="button"
                        @click="router.reload({ preserveScroll: true })"
                        class="p-2 text-slate-500 hover:text-primary dark:text-slate-400 dark:hover:text-primary"
                        title="Refresh"
                    >
                        <span class="material-symbols-outlined">refresh</span>
                    </button>
                </div>
            </div>
        </div>

        <!-- Matching Files Across Event -->
        <div v-if="hasActiveFilter" class="mb-8">
            <div class="flex items-center justify-between mb-3">
                <h2 class="text-base font-bold text-slate-900 dark:text-white flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-[20px]">manage_search</span>
                    Matching Files in Event
                    <span class="px-2 py-0.5 text-xs rounded-full bg-primary/10 text-primary font-bold">{{ searchFiles.length }}</span>
                </h2>
            </div>

            <div class="bg-white dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse">
                        <thead>
                            <tr class="bg-slate-50 dark:bg-slate-800/50 border-b border-slate-200 dark:border-slate-800">
                                <th class="p-4 text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider">File Name</th>
                                <th class="p-4 text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider">Area / Folder</th>
                                <th class="p-4 text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider hidden md:table-cell">Uploaded By</th>
                                <th class="p-4 text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider hidden sm:table-cell">Date</th>
                                <th class="p-4 text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-if="searchFiles.length === 0">
                                <td colspan="5" class="p-10 text-center text-slate-500 dark:text-slate-400 italic text-sm">
                                    No matching files found in this accreditation event.
                                </td>
                            </tr>
                            <tr
                                v-for="file in searchFiles"
                                :key="`${file.id}-${file.area_id}-${file.subfolder}-${file.parameter}-${file.parameter_folder}`"
                                @click="openFileViewerModal(file)"
                                class="group hover:bg-slate-50 dark:hover:bg-slate-800/50 transition-colors cursor-pointer"
                            >
                                <td class="p-4">
                                    <div class="flex items-center gap-3">
                                        <div class="size-9 shrink-0 bg-red-100 dark:bg-red-900/30 rounded-lg flex items-center justify-center text-red-600 dark:text-red-400">
                                            <span class="material-symbols-outlined text-[20px]">{{ getFileIcon(file.extension) }}</span>
                                        </div>
                                        <div class="flex flex-col min-w-0">
                                            <div class="flex items-center gap-1.5">
                                                <span class="font-semibold text-slate-900 dark:text-slate-200 text-sm truncate">{{ file.title }}</span>
                                                <span v-if="file.is_locked" class="inline-flex items-center gap-0.5 px-1.5 py-0.5 rounded text-[10px] font-bold bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300">
                                                    <span class="material-symbols-outlined text-[12px]">lock</span>
                                                    Locked
                                                </span>
                                            </div>
                                            <span class="text-xs text-slate-500">{{ file.original_filename }} • {{ file.size_human }}</span>
                                        </div>
                                    </div>
                                </td>
                                <td class="p-4 text-xs font-medium text-slate-600 dark:text-slate-300">
                                    {{ getFolderLocationLabel(file) || 'Area Root' }}
                                </td>
                                <td class="p-4 text-sm text-slate-600 dark:text-slate-400 hidden md:table-cell">
                                    {{ file.uploaded_by?.name || 'Unknown' }}
                                </td>
                                <td class="p-4 text-sm text-slate-600 dark:text-slate-400 hidden sm:table-cell">
                                    {{ file.created_at_clean }}
                                </td>
                                <td class="p-4 text-right">
                                    <div class="flex items-center justify-end gap-1">
                                        <button
                                            type="button"
                                            @click.stop="openFileViewerModal(file)"
                                            class="p-2 text-slate-400 hover:text-primary hover:bg-primary/5 rounded-lg transition-colors"
                                            title="View Internally"
                                        >
                                            <span class="material-symbols-outlined text-[20px]">visibility</span>
                                        </button>
                                        <button
                                            type="button"
                                            @click.stop="copyPermanentLink(file)"
                                            class="p-2 text-slate-400 hover:text-primary hover:bg-primary/5 rounded-lg transition-colors"
                                            title="Copy Permanent Link"
                                        >
                                            <span class="material-symbols-outlined text-[20px]">link</span>
                                        </button>
                                        <a
                                            v-if="!$page.props.auth.is_accreditor"
                                            :href="route('files.download', file.id)"
                                            @click.stop
                                            class="p-2 text-slate-400 hover:text-emerald-600 hover:bg-emerald-50 rounded-lg transition-colors"
                                            title="Download"
                                        >
                                            <span class="material-symbols-outlined text-[20px]">download</span>
                                        </a>
                                        <Link
                                            :href="getFolderUrl(file)"
                                            @click.stop
                                            class="inline-flex items-center gap-1 px-2.5 py-1.5 text-xs font-bold text-primary bg-primary/10 hover:bg-primary hover:text-white rounded-lg transition-colors"
                                            title="Open Containing Folder"
                                        >
                                            <span class="material-symbols-outlined text-[16px]">folder_open</span>
                                            Open Folder
                                        </Link>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Areas Grid View -->
        <div v-if="viewMode === 'grid'" class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 gap-6 mb-8" id="folder-container">
            <div v-for="area in filteredAreas" :key="area.id"
                class="group cursor-pointer bg-white dark:bg-surface-dark border border-slate-200 dark:border-slate-800 rounded-xl p-5 hover:border-primary/50 hover:shadow-lg transition-all">
                <Link :href="route('areas.slug', { event: event.slug, area: area.slug })">
                    <div class="flex items-start justify-between mb-4">
                        <div class="p-3 bg-amber-50 dark:bg-amber-900/20 text-amber-500 rounded-lg group-hover:bg-primary group-hover:text-white transition-colors">
                            <span class="material-symbols-outlined text-[32px] fill-[1]">folder</span>
                        </div>
                        <span class="text-xs font-bold text-slate-400 dark:text-slate-500 uppercase">AACCUP</span>
                    </div>
                    <h3 class="text-sm font-bold text-slate-900 dark:text-white mb-1">{{ area.code.toUpperCase() }}</h3>
                    <p class="text-xs text-slate-500 dark:text-slate-400 leading-snug line-clamp-2 min-h-[2.5rem]">{{ area.name }}</p>
                    <div class="mt-4 pt-4 border-t border-slate-100 dark:border-slate-800 flex items-center justify-between">
                        <span class="text-xs font-medium text-slate-500">{{ area.files_count }} Files</span>
                        <span class="material-symbols-outlined text-[18px] text-slate-300 group-hover:text-primary transition-colors">arrow_forward</span>
                    </div>
                </Link>
            </div>
        </div>

        <!-- Areas List View -->
        <div v-else class="bg-white dark:bg-surface-dark border border-slate-200 dark:border-slate-800 rounded-xl overflow-hidden shadow-sm mb-8">
            <table class="w-full text-left border-collapse">
                <thead>
                    <tr class="bg-slate-50 dark:bg-slate-800/50 border-b border-slate-200 dark:border-slate-800">
                        <th class="px-6 py-3.5 text-xs font-bold text-slate-500 uppercase tracking-wider">Area</th>
                        <th class="px-6 py-3.5 text-xs font-bold text-slate-500 uppercase tracking-wider">Description</th>
                        <th class="px-6 py-3.5 text-xs font-bold text-slate-500 uppercase tracking-wider">Files</th>
                        <th class="px-6 py-3.5 text-xs font-bold text-slate-500 uppercase tracking-wider text-right">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                    <tr v-for="area in filteredAreas" :key="area.id" class="hover:bg-slate-50 dark:hover:bg-slate-800/40 transition-colors">
                        <td class="px-6 py-4">
                            <div class="flex items-center gap-3">
                                <div class="p-2 bg-amber-50 dark:bg-amber-900/20 text-amber-500 rounded-lg">
                                    <span class="material-symbols-outlined text-[22px]">folder</span>
                                </div>
                                <span class="font-bold text-sm text-slate-900 dark:text-white">{{ area.code.toUpperCase() }}</span>
                            </div>
                        </td>
                        <td class="px-6 py-4 text-sm text-slate-600 dark:text-slate-300">{{ area.name }}</td>
                        <td class="px-6 py-4 text-sm font-medium text-slate-500">{{ area.files_count }} Files</td>
                        <td class="px-6 py-4 text-right">
                            <Link :href="route('areas.slug', { event: event.slug, area: area.slug })" class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-slate-100 dark:bg-slate-800 hover:bg-primary hover:text-white rounded-lg text-xs font-bold transition-colors">
                                Open Area
                                <span class="material-symbols-outlined text-[16px]">arrow_forward</span>
                            </Link>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <FileViewerModal
            v-if="showFileViewerModal"
            :file="selectedFile"
            :currentArea="selectedFileArea"
            @close="closeFileViewerModal"
        />
    </main>
</template>
