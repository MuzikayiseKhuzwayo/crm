<x-mary-card class="border border-base-300 mt-2 {{ $task->is_standby ? 'opacity-60 bg-base-200/30 border-dashed hover:opacity-100 transition-opacity' : '' }}">
    <div class="grid gap-3">
        <div class="flex justify-between items-start">
            <div class="font-bold text-lg">
                <a href="{{ route('laravel-crm.tasks.show', $task) }}" class="link link-hover link-primary">
                    {{ $task->name }}
                </a>
                <div class="flex flex-row gap-1 mt-1">
                    @if($task->completed_at)
                        <x-mary-badge value="{{ ucfirst(__('laravel-crm::lang.complete')) }}" class="badge-sm badge-success" />
                    @elseif($task->uncompleted_at)
                        <x-mary-badge value="Uncompleted" class="badge-sm badge-error text-white" />
                    @elseif($task->is_standby)
                        <x-mary-badge value="Account Standby" class="badge-sm badge-neutral" />
                        @if($task->due_at && $task->due_at->isPast())
                            <x-mary-badge value="Overdue" class="badge-sm badge-error text-white font-bold" />
                        @endif
                    @else
                        @if($task->due_at && $task->due_at->isPast())
                            <x-mary-badge value="Overdue" class="badge-sm badge-error text-white font-bold" />
                        @else
                            <x-mary-badge value="{{ ucfirst(__('laravel-crm::lang.pending')) }}" class="badge-sm badge-primary" />
                        @endif
                    @endif
                    @if($task->start_at)
                        <x-mary-badge value="{{ ucfirst(__('laravel-crm::lang.start_at')) }} {{ $task->start_at->format('h:i A') }} {{ __('laravel-crm::lang.on') }} {{ $task->start_at->toFormattedDateString() }}" class="badge-soft badge-sm" />
                    @endif
                    @if($task->due_at)
                        <x-mary-badge value="{{ ucfirst(__('laravel-crm::lang.due')) }} {{ $task->due_at->format('h:i A') }} {{ __('laravel-crm::lang.on') }} {{ $task->due_at->toFormattedDateString() }}" class="badge-soft badge-sm" />
                    @endif
                </div>
                @if($task->is_standby)
                    <div class="text-xs text-base-content/60 italic flex items-center gap-1.5 mt-1.5">
                        <x-mary-icon name="o-pause-circle" class="w-4 h-4 text-warning shrink-0" />
                        <span>Account on standby in relay queue. Task will become actionable when outreach rotates to this contact.</span>
                    </div>
                @endif
                @if($related && $task->taskable)
                    <div class="flex flex-row items-center gap-2 mt-1">
                        @if(class_basename($task->taskable->getMorphClass()) == 'Lead')
                            <x-mary-icon name="o-funnel" class="text-sm text-primary" />
                            <span class="text-sm">
                                <a href="{{ route('laravel-crm.leads.show', $task->taskable) }}" class="link link-hover link-primary">{{ $task->taskable->title }}</a>
                            </span>
                        @elseif(class_basename($task->taskable->getMorphClass()) == 'Person')
                            <x-mary-icon name="fas.user-circle" class="text-sm" />
                            <span class="text-sm">
                                <a href="{{ route('laravel-crm.people.show', $task->taskable) }}" class="link link-hover link-primary">{{ $task->taskable->name }}</a>
                            </span>
                        @elseif(class_basename($task->taskable->getMorphClass()) == 'Organization')
                            <x-mary-icon name="fas.building" class="text-sm" />
                            <span class="text-sm">
                                <a href="{{ route('laravel-crm.organizations.show', $task->taskable) }}" class="link link-hover link-primary">{{ $task->taskable->name }}</a>
                            </span>
                        @endif

                        @if($linkedinUrl = $task->linkedin_url)
                            <a href="{{ $linkedinUrl }}" target="_blank" rel="noopener noreferrer" class="btn btn-xs btn-outline btn-primary gap-1" title="Open LinkedIn Profile">
                                <x-mary-icon name="o-arrow-top-right-on-square" class="w-3 h-3" />
                                <span>LinkedIn</span>
                            </a>
                        @endif
                    </div>
                @endif
            </div>
            <div class="flex items-center gap-2">
                @if($linkedinUrl = $task->linkedin_url)
                    <a href="{{ $linkedinUrl }}" target="_blank" rel="noopener noreferrer" class="btn btn-xs btn-outline btn-primary gap-1" title="Open LinkedIn Profile">
                        <x-mary-icon name="o-arrow-top-right-on-square" class="w-3 h-3" />
                        <span>LinkedIn</span>
                    </a>
                @endif
                <x-mary-button link="{{ route('laravel-crm.tasks.show', $task) }}" icon="o-eye" class="btn-xs btn-outline btn-primary" label="{{ ucfirst(__('laravel-crm::lang.view')) }}" responsive />
                @can('edit crm tasks')
                    @if(! $completed_at)
                        <x-mary-dropdown class="btn-xs btn-outline {{ ($task->due_at && $task->due_at->isPast()) ? 'btn-warning font-semibold' : 'btn-neutral' }} gap-1" right>
                            <x-slot:trigger>
                                <x-mary-icon name="o-arrow-path" class="w-3 h-3" />
                                <span class="hidden sm:inline">Rebase</span>
                            </x-slot:trigger>
                            <x-mary-menu-item wire:click="rebase(1)" title="Light (+1 Day - Tomorrow)" icon="o-clock" />
                            <x-mary-menu-item wire:click="rebase(2)" title="Light (+2 Days - 48h)" icon="o-clock" />
                            <x-mary-menu-item wire:click="rebase(3)" title="Medium (+3 Days)" icon="o-bolt" />
                            <x-mary-menu-item wire:click="rebase(5)" title="Moderate (+5 Days - 1 Wk)" icon="o-calendar" />
                            <x-mary-menu-item wire:click="rebase(7)" title="Deep (+7 Days)" icon="o-calendar-days" />
                            @if($task->original_span_days && !in_array($task->original_span_days, [1, 2, 3, 5, 7]))
                                <x-mary-menu-separator />
                                <x-mary-menu-item wire:click="rebase({{ $task->original_span_days }})" title="Original Span (+{{ $task->original_span_days }} Days)" icon="o-arrow-path" />
                            @endif
                        </x-mary-dropdown>
                    @endif
                @endcan
                @canany(['edit crm tasks', 'delete crm tasks'])
                    <x-mary-dropdown right>
                        <x-slot:trigger>
                            <x-mary-icon name="o-ellipsis-horizontal" />
                        </x-slot:trigger>
                        <x-mary-menu-item link="{{ route('laravel-crm.tasks.show', $task) }}" title="{{ ucfirst(__('laravel-crm::lang.view')) }}" icon="o-eye" />
                        @can('edit crm tasks')
                            <x-mary-menu-item wire:click="edit" title="{{ ucfirst(__('laravel-crm::lang.edit')) }}" icon="o-pencil-square" />
                            @if(! $completed_at)
                                <x-mary-menu-item wire:click="complete" title="{{ ucfirst(__('laravel-crm::lang.complete')) }}" icon="o-check" />
                                <x-mary-menu-separator />
                                <x-mary-menu-item wire:click="rebase(1)" title="Rebase: Light (+1d)" icon="o-arrow-path" />
                                <x-mary-menu-item wire:click="rebase(3)" title="Rebase: Medium (+3d)" icon="o-bolt" />
                                <x-mary-menu-item wire:click="rebase(7)" title="Rebase: Deep (+7d)" icon="o-calendar-days" />
                            @endif
                        @endcan
                        @can('delete crm tasks')
                            <x-mary-menu-item onclick="document.getElementById('modalDeleteTaskItem-{{ $task->id }}-{{ $this->getId() }}')?.showModal()" title="{{ ucfirst(__('laravel-crm::lang.delete')) }}" icon="o-trash" />
                        @endcan
                    </x-mary-dropdown>
                @endcanany
            </div>
        </div>

        @if($editing)
            <x-mary-form wire:submit="update">
                <div class="grid gap-3">
                    <x-mary-input wire:model="name" label="{{ ucfirst(__('laravel-crm::lang.task')) }}" />
                    @include('laravel-crm::livewire.tasks.partials.schedule-fields')
                    <x-mary-textarea wire:model="description" label="{{ ucfirst(__('laravel-crm::lang.further_details')) }}" rows="5" />
                    <x-mary-select label="{{ ucfirst(__('laravel-crm::lang.who_requested_the_task')) }}" wire:model="user_owner_id" :options="$users" />
                    <x-mary-select label="{{ ucfirst(__('laravel-crm::lang.who_is_responsible')) }}" wire:model="user_assigned_id" :options="$users" />
                </div>
                <x-slot:actions>
                    <x-mary-button wire:click="cancel" label="{{ ucfirst(__('laravel-crm::lang.cancel')) }}" type="button" />
                    @can('edit crm tasks')
                        <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.save_changes')) }}" class="btn-primary text-white" type="submit" spinner="update" />
                    @endcan
                </x-slot:actions>
            </x-mary-form>
        @else
            @if($task->description)
                <div>{!! $task->description !!}</div>
            @endif
            @if(! $task->completed_at && $task->uncompleted_at && $task->uncompleted_reason)
                <div class="rounded-lg border border-error/40 bg-error/10 px-3 py-2 text-xs text-base-content">
                    <span class="font-semibold text-error">Uncompleted reason:</span> {{ $task->uncompleted_reason }}
                </div>
            @endif
            <div class="flex flex-row gap-2">
                @if($task->ownerUser)
                    <small>{{ ucfirst(__('laravel-crm::lang.requested_by')) }} <a href="{{ route('laravel-crm.users.show', $task->ownerUser) }}" class="link link-hover link-primary">{{ $task->ownerUser->name }}</a></small>
                @endif
                @if($task->ownerUser && $task->assignedToUser)
                    <small>|</small>
                @endif
                @if($task->assignedToUser)
                    <small>{{ ucfirst(__('laravel-crm::lang.assigned_to')) }} <a href="{{ route('laravel-crm.users.show', $task->assignedToUser) }}" class="link link-hover link-primary">{{ $task->assignedToUser->name }}</a></small>
                @endif
            </div>
        @endif

        @can('delete crm tasks')
            <dialog id="modalDeleteTaskItem-{{ $task->id }}-{{ $this->getId() }}" class="modal">
                <div class="modal-box text-left">
                    <h3 class="text-lg font-bold">Delete task?</h3>
                    <p class="py-4">You're about to delete this task. This action cannot be reversed.</p>
                    <div class="modal-action">
                        <form method="dialog">
                            <button class="btn">{{ ucfirst(__('laravel-crm::lang.cancel')) }}</button>
                            <button wire:click="delete" class="btn btn-error text-white">{{ ucfirst(__('laravel-crm::lang.delete')) }}</button>
                        </form>
                    </div>
                </div>
            </dialog>
        @endcan
    </div>
</x-mary-card>

