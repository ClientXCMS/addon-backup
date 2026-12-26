<?php
/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * Personal and non-commercial use of this source code is permitted.
 * However, any use in a project that generates profit (directly or indirectly),
 * or any reuse for commercial purposes, requires prior authorization from CLIENTXCMS.
 *
 * To request permission or for more information, please contact our support:
 * https://clientxcms.com/client/support
 *
 * Learn more about CLIENTXCMS License at:
 * https://clientxcms.com/eula
 *
 * Year: 2025
 */
?>

@extends('admin/settings/sidebar')
@section('title', __($translatePrefix . '.show.title', ['name' => $item->name]))
@section('setting')
<div class="container mx-auto">
    <form method="POST" action="{{ route($routePath .'.update', [$item]) }}">
        <div class="flex flex-col">
            <div class="-m-1.5 overflow-x-auto">
                <div class="p-1.5 min-w-full inline-block align-middle">
                    <div class="card">
                        <div class="card-heading">
                            @csrf
                            @method('PUT')
                            <div>
                                <h2 class="text-xl font-semibold text-gray-800 dark:text-gray-200">
                                    {{ __($translatePrefix . '.show.title', ['name' => $item->name]) }}
                                </h2>
                                <p class="text-sm text-gray-600 dark:text-gray-400">
                                    {{ __($translatePrefix. '.show.subheading', ['date' => $item->created_at->format('d/m/y')]) }}
                                </p>
                            </div>
                            <div class="mt-4 flex items-center space-x-4 sm:mt-0">
                                <button class="btn btn-primary">
                                    {{ __('admin.updatedetails') }}
                                </button>
                            </div>
                        </div>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                @include('admin/shared/input', ['name' => 'name', 'label' => __('global.name'), 'value' => old('name', $item->name)])
                            </div>
                            <div>
                                @include('admin/shared/select', ['name' => 'driver', 'label' => __($translatePrefix . '.driver'), 'value' => old('driver', $item->driver), 'options' => $drivers])
                            </div>
                            <div>
                                @include('admin/shared/input', ['name' => 'frequency_hours', 'type' => 'number', 'label' => __($translatePrefix . '.frequency_hours'), 'value' => old('frequency_hours', $item->frequency_hours)])
                            </div>
                            <div>
                                @include('admin/shared/input', ['name' => 'retention_days', 'type' => 'number', 'label' => __($translatePrefix . '.retention_days'), 'value' => old('retention_days', $item->retention_days)])
                            </div>
                            <div class="col-span-2">
                                @include('admin/shared/checkbox', ['name' => 'enabled', 'label' => __($translatePrefix . '.enabled'), 'checked' => old('enabled', $item->enabled)])
                            </div>
                        </div>

                        @include('backup_admin::providers.configuration')
                    </div>
                </div>
            </div>
        </div>
    </form>

    <!-- Backup Logs -->
    @if(isset($logs) && count($logs) > 0)
    <div class="card mt-4">
        <div class="card-heading">
            <h3 class="text-lg font-semibold text-gray-800 dark:text-gray-200">{{ __('backup::providers.logs') }}</h3>
        </div>
        <div class="border rounded-lg overflow-hidden dark:border-gray-700">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead>
                    <tr>
                        <th class="px-4 py-2 text-left text-xs font-semibold uppercase">{{ __('backup::providers.log.date') }}</th>
                        <th class="px-4 py-2 text-left text-xs font-semibold uppercase">{{ __('backup::providers.log.status') }}</th>
                        <th class="px-4 py-2 text-left text-xs font-semibold uppercase">{{ __('backup::providers.log.type') }}</th>
                        <th class="px-4 py-2 text-left text-xs font-semibold uppercase">{{ __('backup::providers.log.duration') }}</th>
                        <th class="px-4 py-2 text-left text-xs font-semibold uppercase">{{ __('backup::providers.log.error') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                    @foreach($logs as $log)
                    <tr class="bg-white dark:bg-slate-900">
                        <td class="px-4 py-3 text-sm text-gray-900 dark:text-gray-200">{{ $log->created_at->format('Y-m-d H:i') }}</td>
                        <td class="px-4 py-3 text-sm">
                            @if($log->status === 'success')
                            <span class="inline-flex items-center gap-1.5 py-0.5 px-2 rounded-full text-xs font-medium bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200">
                                <i class="bi bi-check-circle"></i> {{ __('backup::providers.log.success') }}
                            </span>
                            @elseif($log->status === 'failed')
                            <span class="inline-flex items-center gap-1.5 py-0.5 px-2 rounded-full text-xs font-medium bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200">
                                <i class="bi bi-x-circle"></i> {{ __('backup::providers.log.failed') }}
                            </span>
                            @else
                            <span class="inline-flex items-center gap-1.5 py-0.5 px-2 rounded-full text-xs font-medium bg-yellow-100 text-yellow-800 dark:bg-yellow-900 dark:text-yellow-200">
                                <i class="bi bi-arrow-repeat"></i> {{ __('backup::providers.log.running') }}
                            </span>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-sm text-gray-900 dark:text-gray-200">{{ $log->type ?? '-' }}</td>
                        <td class="px-4 py-3 text-sm text-gray-900 dark:text-gray-200">{{ $log->duration ? $log->duration . 's' : '-' }}</td>
                        <td class="px-4 py-3 text-sm text-red-600 dark:text-red-400">{{ Str::limit($log->error_message, 50) }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
    @endif
</div>
@endsection