<?php

use Livewire\Volt\Component;
use App\Models\Tag;
use App\Services\TagService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

new class extends Component {
    public $name = '';
    public $color = '#6366f1';

    public $search = '';

    public $editingTagId = null;
    public $editName = '';
    public $editColor = '#6366f1';

    // Delete & Reassign Modal State
    public $deletingTagId = null;
    public $deletingTagName = '';
    public $deletingTxCount = 0;
    public $deletingBudgetCount = 0;
    public $reassignToTag = '';

    public function createTag(TagService $tagService)
    {
        $user = Auth::user();

        $this->validate([
            'name' => $tagService->getNameRules($user),
            'color' => $tagService->getColorRules(),
        ]);

        $tagService->createTag([
            'name' => $this->name,
            'color' => $this->color,
            'user_id' => $user->id,
        ]);

        $this->reset(['name']);
        $this->color = '#6366f1';
        session()->flash('tag-message', 'Tag created successfully.');
    }

    public function editTag($id, TagService $tagService)
    {
        $tag = $tagService->getTagById($id, Auth::id());

        $this->editingTagId = $id;
        $this->editName = $tag->name;
        $this->editColor = $tag->color;
    }

    public function updateTag(TagService $tagService)
    {
        $user = Auth::user();

        $this->validate([
            'editName' => $tagService->getNameRules($user, $this->editingTagId),
            'editColor' => $tagService->getColorRules(),
        ]);

        $tagService->updateTag($this->editingTagId, $user->id, [
            'name' => $this->editName,
            'color' => $this->editColor,
        ]);

        $this->cancelEdit();
        session()->flash('tag-message', 'Category updated and synced across existing transactions & budgets.');
    }

    public function confirmDeleteTag($id, TagService $tagService)
    {
        $tag = $tagService->getTagById((int) $id, Auth::id());
        $usage = $tagService->getTagUsage((int) $id, Auth::id());

        $this->deletingTagId = $tag->id;
        $this->deletingTagName = $tag->name;
        $this->deletingTxCount = $usage['transactions'];
        $this->deletingBudgetCount = $usage['budgets'];
        $this->reassignToTag = '';
    }

    public function cancelDeleteTag()
    {
        $this->reset(['deletingTagId', 'deletingTagName', 'deletingTxCount', 'deletingBudgetCount', 'reassignToTag']);
    }

    public function deleteTag($id = null, TagService $tagService = null)
    {
        $tagService = $tagService ?? app(TagService::class);
        $targetId = $id ?? $this->deletingTagId;
        if (!$targetId) {
            return;
        }

        $reassignTarget = $id === null && trim((string) $this->reassignToTag) !== ''
            ? trim((string) $this->reassignToTag)
            : null;

        $deletedName = $this->deletingTagName;
        $tagService->deleteTag((int) $targetId, Auth::id(), $reassignTarget);

        if ((int) $this->editingTagId === (int) $targetId) {
            $this->cancelEdit();
        }

        $this->cancelDeleteTag();

        if ($reassignTarget) {
            session()->flash('tag-message', "Category \"{$deletedName}\" deleted and reassigned to \"{$reassignTarget}\".");
        } else {
            session()->flash('tag-message', 'Category deleted successfully.');
        }
    }

    public function cancelEdit()
    {
        $this->reset(['editingTagId', 'editName', 'editColor']);
    }

    public function with(TagService $tagService)
    {
        $allTags = $tagService->getTags(Auth::id());
        $filteredTags = trim((string) $this->search) !== ''
            ? $tagService->getTags(Auth::id(), $this->search)
            : $allTags;

        $customTags = $filteredTags->filter(fn ($t) => (int) $t->id >= 0)->values();
        $systemTags = $filteredTags->filter(fn ($t) => (int) $t->id < 0)->values();

        $reassignOptions = $this->deletingTagId
            ? $allTags->filter(fn ($t) => (int) $t->id !== (int) $this->deletingTagId)->values()
            : collect();

        return [
            'tags' => $filteredTags,
            'customTags' => $customTags,
            'systemTags' => $systemTags,
            'reassignOptions' => $reassignOptions,
        ];
    }
};
?>

<div class="p-6 w-full mx-auto space-y-8">
    <div class="bg-white rounded-3xl shadow-xl border border-slate-100 overflow-hidden">
        <div class="p-8 text-white" style="background: linear-gradient(to bottom right, #7c3aed, #4f46e5);">
            <h2 class="text-2xl font-bold">Manage Tags</h2>
            <p style="color: #c4b5fd;" class="mt-1">Create color-coded tags to categorize your transactions</p>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-3 divide-y md:divide-y-0 md:divide-x divide-slate-100">
            <!-- Form -->
            <div class="p-8 space-y-6 bg-slate-50">
                @if($editingTagId)
                    <h3 class="text-lg font-bold text-slate-800">Edit Tag</h3>
                    <form wire:submit="updateTag" class="space-y-4">
                        <div class="space-y-1">
                            <label class="text-xs font-bold text-slate-500 uppercase ml-1">Tag Name</label>
                            <input type="text" wire:model="editName"
                                class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 transition-all"
                                placeholder="e.g. Food, Rent">
                            @error('editName') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                        </div>
                        <div class="space-y-1">
                            <label class="text-xs font-bold text-slate-500 uppercase ml-1">Color</label>
                            <div style="display: flex; align-items: center; gap: 12px;">
                                <input type="color" wire:model="editColor"
                                    style="height: 42px; width: 42px; border: 2px solid #e2e8f0; border-radius: 12px; cursor: pointer; padding: 2px;">
                                <input type="text" wire:model="editColor"
                                    class="flex-1 px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 transition-all font-mono text-sm"
                                    placeholder="#6366f1">
                            </div>
                        </div>
                        <div class="flex gap-2">
                            <button type="submit"
                                class="flex-1 py-3 bg-indigo-600 text-white rounded-xl font-bold hover:bg-indigo-700 transition-all">
                                Update
                            </button>
                            <button type="button" wire:click="cancelEdit"
                                class="px-4 py-3 bg-white border border-slate-200 text-slate-600 rounded-xl font-bold hover:bg-slate-100 transition-all">
                                Cancel
                            </button>
                        </div>
                    </form>
                @else
                    <h3 class="text-lg font-bold text-slate-800">Create Tag</h3>
                    <form wire:submit="createTag" class="space-y-4">
                        <div class="space-y-1">
                            <label class="text-xs font-bold text-slate-500 uppercase ml-1">Tag Name</label>
                            <input type="text" wire:model="name"
                                class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 transition-all"
                                placeholder="e.g. Food, Rent, Salary">
                            @error('name') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                        </div>
                        <div class="space-y-1">
                            <label class="text-xs font-bold text-slate-500 uppercase ml-1">Color</label>
                            <div style="display: flex; align-items: center; gap: 12px;">
                                <input type="color" wire:model="color"
                                    style="height: 42px; width: 42px; border: 2px solid #e2e8f0; border-radius: 12px; cursor: pointer; padding: 2px;">
                                <input type="text" wire:model="color"
                                    class="flex-1 px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 transition-all font-mono text-sm"
                                    placeholder="#6366f1">
                            </div>
                        </div>
                        <button type="submit"
                            class="w-full py-3 bg-indigo-600 text-white rounded-xl font-bold hover:bg-indigo-700 transition-all shadow-lg shadow-indigo-100">
                            Create Tag
                        </button>
                    </form>
                @endif

                @if (session()->has('tag-message'))
                    <div class="bg-emerald-50 text-emerald-700 p-4 rounded-2xl text-sm border border-emerald-100">
                        {{ session('tag-message') }}
                    </div>
                @endif
            </div>

            <!-- Tags List -->
            <div class="p-8 md:col-span-2 space-y-8">
                <!-- Search Header -->
                <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4">
                    <div>
                        <h3 class="text-lg font-bold text-slate-800">Categories</h3>
                        <p class="text-xs text-slate-400 mt-0.5">Custom categories are separated from built-in system defaults</p>
                    </div>

                    <div class="relative w-full sm:w-64">
                        <span class="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24"
                                stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                            </svg>
                        </span>
                        <input type="text" wire:model.live.debounce.300ms="search" placeholder="Search categories..."
                            class="w-full pl-10 pr-4 py-2 bg-slate-50 border border-slate-200 rounded-xl text-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all">
                    </div>
                </div>

                <!-- Custom Categories Section -->
                <section class="space-y-3.5">
                    <div class="flex items-center justify-between">
                        <div class="flex items-center gap-2">
                            <span class="h-2.5 w-2.5 rounded-full bg-indigo-500"></span>
                            <h4 class="text-xs font-black uppercase tracking-wider text-slate-600">Custom Categories</h4>
                            <span class="px-2 py-0.5 rounded-md text-[10px] font-black bg-indigo-50 text-indigo-600 border border-indigo-100">
                                {{ $customTags->count() }}
                            </span>
                        </div>
                    </div>

                    @if($customTags->isEmpty())
                        <div class="bg-slate-50 p-6 rounded-2xl border border-dashed border-slate-200 text-center">
                            <p class="text-sm text-slate-500 font-medium">
                                {{ trim((string) $search) !== '' ? 'No custom categories match your search.' : 'No custom categories yet. Create your first one on the left!' }}
                            </p>
                        </div>
                    @else
                        <div class="flex flex-wrap gap-3">
                            @foreach($customTags as $tag)
                                <div wire:key="custom-tag-{{ $tag->id }}"
                                    class="flex items-center gap-2.5 px-4 py-2.5 bg-white border border-slate-200 rounded-2xl transition-all hover:shadow-md hover:border-slate-300 group">
                                    <div class="h-3.5 w-3.5 rounded-full shrink-0" style="background-color: {{ $tag->color }};"></div>
                                    <span class="text-sm font-semibold text-slate-800">{{ $tag->name }}</span>

                                    <div class="flex items-center gap-1 ml-1">
                                        <button type="button" wire:click="editTag({{ $tag->id }})"
                                            class="p-1 text-slate-400 hover:text-indigo-600 hover:bg-indigo-50 rounded-lg transition-all"
                                            title="Edit category">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5" viewBox="0 0 20 20" fill="currentColor">
                                                <path d="M13.586 3.586a2 2 0 112.828 2.828l-.793.793-2.828-2.828.793-.793zM11.379 5.793L3 14.172V17h2.828l8.38-8.379-2.83-2.828z" />
                                            </svg>
                                        </button>
                                        <button type="button" wire:click="confirmDeleteTag({{ $tag->id }})"
                                            class="p-1 text-slate-400 hover:text-rose-600 hover:bg-rose-50 rounded-lg transition-all"
                                            title="Delete category">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5" viewBox="0 0 20 20" fill="currentColor">
                                                <path fill-rule="evenodd" d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z" clip-rule="evenodd" />
                                            </svg>
                                        </button>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </section>

                <!-- System Tags Section -->
                <section class="pt-6 border-t border-slate-100 space-y-3.5">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex items-center gap-2">
                            <span class="h-2.5 w-2.5 rounded-full bg-slate-400"></span>
                            <h4 class="text-xs font-black uppercase tracking-wider text-slate-500">System Tags</h4>
                            <span class="px-2 py-0.5 rounded-md text-[10px] font-black bg-slate-100 text-slate-500 border border-slate-200">
                                {{ $systemTags->count() }}
                            </span>
                        </div>
                        <span class="text-[11px] font-medium text-slate-400">Built-in defaults &bull; Read-only</span>
                    </div>

                    @if($systemTags->isEmpty())
                        <p class="text-xs text-slate-400 italic">No system tags match your search.</p>
                    @else
                        <div class="flex flex-wrap gap-3">
                            @foreach($systemTags as $tag)
                                <div wire:key="system-tag-{{ $tag->id }}"
                                    class="flex items-center gap-2.5 px-4 py-2.5 bg-slate-50/80 border border-slate-200/80 rounded-2xl">
                                    <div class="h-3.5 w-3.5 rounded-full shrink-0" style="background-color: {{ $tag->color }};"></div>
                                    <span class="text-sm font-semibold text-slate-700">{{ $tag->name }}</span>
                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg bg-white border border-slate-200 text-[10px] font-bold uppercase tracking-wider text-slate-500 ml-1">
                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-2.5 w-2.5" viewBox="0 0 20 20" fill="currentColor">
                                            <path fill-rule="evenodd" d="M5 9V7a5 5 0 0110 0v2a2 2 0 012 2v5a2 2 0 01-2 2H5a2 2 0 01-2-2v-5a2 2 0 012-2zm8-2v2H7V7a3 3 0 016 0z" clip-rule="evenodd" />
                                        </svg>
                                        System
                                    </span>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </section>
            </div>
        </div>
    </div>

    <!-- Usage-Aware Delete & Reassign Modal -->
    @if($deletingTagId)
        <div class="fixed inset-0 z-[100] flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-sm"
            role="dialog" aria-modal="true" wire:click.self="cancelDeleteTag" @keydown.escape.window="$wire.cancelDeleteTag()">
            <div class="bg-white rounded-3xl shadow-2xl border border-slate-100 max-w-md w-full p-7 space-y-5">
                <div class="h-14 w-14 flex items-center justify-center mx-auto rounded-2xl bg-rose-50 text-rose-600">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                    </svg>
                </div>

                <div class="text-center">
                    <h3 class="text-xl font-bold text-slate-900">Delete "{{ $deletingTagName }}"?</h3>
                    @if($deletingTxCount > 0 || $deletingBudgetCount > 0)
                        <div class="mt-3 p-3.5 rounded-2xl bg-amber-50 border border-amber-200/70 text-amber-800 text-xs font-semibold leading-relaxed">
                            This category is currently used in
                            <span class="font-black">{{ $deletingTxCount }} {{ Str::plural('transaction', $deletingTxCount) }}</span>
                            @if($deletingBudgetCount > 0)
                                and <span class="font-black">{{ $deletingBudgetCount }} {{ Str::plural('monthly budget', $deletingBudgetCount) }}</span>
                            @endif.
                            Your transactions will <span class="underline">never</span> be deleted.
                        </div>
                    @else
                        <p class="text-sm text-slate-500 mt-2">
                            This category is not used in any transactions or budgets yet.
                        </p>
                    @endif
                </div>

                @if($deletingTxCount > 0 || $deletingBudgetCount > 0)
                    <div class="space-y-1.5">
                        <label class="text-xs font-bold text-slate-500 uppercase ml-1">Reassign Records To (Optional)</label>
                        <select wire:model="reassignToTag"
                            class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all text-sm font-semibold text-slate-800">
                            <option value="">Don't reassign (keep "{{ $deletingTagName }}" on old records)</option>
                            @foreach($reassignOptions as $opt)
                                <option value="{{ $opt->name }}">{{ $opt->name }}</option>
                            @endforeach
                        </select>
                        <p class="text-[11px] text-slate-400 pl-1">
                            Choosing a category moves all linked transactions &amp; budgets to it before deleting.
                        </p>
                    </div>
                @endif

                <div class="flex gap-3 pt-1">
                    <button type="button" wire:click="cancelDeleteTag"
                        class="flex-1 py-3 bg-slate-100 text-slate-700 rounded-xl font-bold hover:bg-slate-200 transition-all">
                        Cancel
                    </button>
                    <button type="button" wire:click="deleteTag" wire:loading.attr="disabled"
                        class="flex-1 py-3 bg-rose-600 text-white rounded-xl font-bold hover:bg-rose-700 transition-all shadow-md shadow-rose-100 disabled:opacity-60">
                        <span wire:loading.remove wire:target="deleteTag">Delete Category</span>
                        <span wire:loading wire:target="deleteTag">Deleting...</span>
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>