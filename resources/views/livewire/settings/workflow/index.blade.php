<div class="space-y-6">
    <form wire:submit="saveWorkflowMode" class="rounded-lg border border-slate-200 bg-white p-4 shadow-sm dark:border-slate-700 dark:bg-slate-900">
        <h2 class="text-base font-semibold text-slate-900 dark:text-slate-100">Workflow mode ya kituo</h2>
        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Mabadiliko yanatumika kwa visits mpya tu. Visits zilizo wazi zinamaliza kwa mode zilizoanza nayo.</p>

        <div class="mt-4 grid gap-3 md:grid-cols-2">
            @foreach($workflowModes as $mode)
                <label wire:key="workflow-mode-{{ $mode->value }}" class="flex cursor-pointer items-start gap-3 rounded-lg border p-4 {{ $workflowMode === $mode->value ? 'border-primary bg-primary/5' : 'border-slate-200 dark:border-slate-700' }}">
                    <input type="radio" wire:model.live="workflowMode" value="{{ $mode->value }}" class="mt-1 text-primary focus:ring-primary">
                    <span>
                        <span class="block text-sm font-medium text-slate-900 dark:text-slate-100">{{ $mode->label() }}</span>
                        <span class="block text-xs text-slate-500 dark:text-slate-400">{{ $mode->description() }}</span>
                    </span>
                </label>
            @endforeach
        </div>
        <x-input-error :messages="$errors->get('workflowMode')" />

        @if($workflowMode === \App\Enums\WorkflowMode::BillingOnly->value)
            <label class="mt-4 flex items-start gap-3 text-sm">
                <x-checkbox wire:model="receptionReceivesPayment" class="mt-0.5" />
                <span>
                    <span class="font-medium text-slate-900 dark:text-slate-100">Reception apokee malipo</span>
                    <span class="block text-slate-500 dark:text-slate-400">Reception anafanya kazi ya cashier pia: anapokea malipo ya consultation, vipimo na dawa.</span>
                </span>
            </label>
        @endif

        <div class="mt-4 flex justify-end">
            <x-primary-button type="submit">Hifadhi mode</x-primary-button>
        </div>
    </form>

    @if($workflowMode === \App\Enums\WorkflowMode::BillingOnly->value)
        <form wire:submit="saveDirectProcedures" class="rounded-lg border border-slate-200 bg-white p-4 shadow-sm dark:border-slate-700 dark:bg-slate-900">
            <h2 class="text-base font-semibold text-slate-900 dark:text-slate-100">Procedure za kulipia Reception moja kwa moja</h2>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Procedure ulizowasha zinaonekana chini ya jina la mgonjwa wakati wa kusajili. Mgonjwa analipia hapo hapo na hapiti OPD. Procedure isiyo na bei ya cash haionekani Reception.</p>
            @if($procedures->isEmpty())
                <p class="mt-4 rounded-md bg-slate-50 p-3 text-sm text-slate-600 dark:bg-slate-800 dark:text-slate-300">Hakuna procedure iliyosajiliwa. Ongeza procedure kwenye Services.</p>
            @else
                <div class="mt-4 grid max-h-96 gap-2 overflow-y-auto sm:grid-cols-2">
                    @foreach($procedures as $procedure)
                        <label wire:key="direct-procedure-setting-{{ $procedure->id }}" class="flex cursor-pointer items-center justify-between gap-3 rounded-md border border-slate-200 px-3 py-2 text-sm dark:border-slate-700">
                            <span class="flex min-w-0 items-center gap-2">
                                <x-checkbox wire:model="directProcedureIds" value="{{ $procedure->id }}" />
                                <span class="truncate text-slate-900 dark:text-slate-100">{{ $procedure->name }}</span>
                            </span>
                            <span @class(['shrink-0 text-xs', 'text-slate-500' => $procedure->cash_price > 0, 'font-semibold text-red-600' => ! ($procedure->cash_price > 0)])>{{ $procedure->cash_price > 0 ? 'TSh '.number_format($procedure->cash_price, 0) : 'Haina bei' }}</span>
                        </label>
                    @endforeach
                </div>
                <div class="mt-4 flex justify-end">
                    <x-primary-button type="submit">Hifadhi procedures</x-primary-button>
                </div>
            @endif
        </form>
    @endif

    <div class="grid gap-4 md:grid-cols-2">
        @foreach($workflowSettings as $key => $setting)
            <label wire:key="workflow-setting-{{ $key }}" class="flex items-center justify-between rounded-lg border border-slate-200 bg-white p-4 shadow-sm dark:border-slate-700 dark:bg-slate-900">
                <span class="pr-4">
                    <span class="block text-sm font-medium text-slate-900 dark:text-slate-100">{{ $setting['label'] }}</span>
                    <span class="text-xs text-slate-500 dark:text-slate-400">{{ $setting['description'] }}</span>
                </span>
                <input type="checkbox" wire:model="settings.{{ $key }}" class="h-5 w-5 shrink-0 rounded border-slate-300 text-blue-600 focus:ring-blue-500">
            </label>
        @endforeach
    </div>
    <p class="-mt-3 text-xs text-slate-500 dark:text-slate-400">Triage ya OPD inawashwa kwenye Departments → "Requires Triage"; ya RCH kwenye RCH Preferences.</p>

    <div class="overflow-hidden rounded-lg border border-slate-200 bg-white shadow-sm dark:border-slate-700 dark:bg-slate-900">
        <div class="border-b border-slate-200 px-4 py-3 dark:border-slate-700">
            <h2 class="text-base font-semibold text-slate-900 dark:text-slate-100">Department Queues</h2>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-700">
                <thead class="bg-slate-50 dark:bg-slate-800">
                    <tr>
                        <th class="px-4 py-3 text-left font-medium text-slate-600 dark:text-slate-300">Department</th>
                        <th class="px-4 py-3 text-left font-medium text-slate-600 dark:text-slate-300">Prefix</th>
                        <th class="px-4 py-3 text-left font-medium text-slate-600 dark:text-slate-300">Active</th>
                        <th class="px-4 py-3 text-left font-medium text-slate-600 dark:text-slate-300">Print Tickets</th>
                        <th class="px-4 py-3 text-left font-medium text-slate-600 dark:text-slate-300">Display</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                    @foreach($departmentQueues as $queue)
                        <tr>
                            <td class="px-4 py-3 text-slate-900 dark:text-slate-100">{{ $queue->department?->name }}</td>
                            <td class="px-4 py-3"><input wire:model="queues.{{ $queue->id }}.queue_prefix" class="w-24 rounded-md border-slate-300 bg-white text-sm dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100"></td>
                            <td class="px-4 py-3"><input type="checkbox" wire:model="queues.{{ $queue->id }}.is_active" class="rounded border-slate-300 text-blue-600"></td>
                            <td class="px-4 py-3"><input type="checkbox" wire:model="queues.{{ $queue->id }}.print_tickets" class="rounded border-slate-300 text-blue-600"></td>
                            <td class="px-4 py-3"><input type="checkbox" wire:model="queues.{{ $queue->id }}.display_screen_enabled" class="rounded border-slate-300 text-blue-600"></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="flex justify-end border-t border-slate-200 px-4 py-3 dark:border-slate-700">
            <button wire:click="save" class="rounded-md bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">Save Settings</button>
        </div>
    </div>
</div>
