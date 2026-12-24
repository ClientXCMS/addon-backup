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
@section('title', __($translatePrefix . '.create.title'))
@section('setting')
<div class="container mx-auto">
    <form method="POST" action="{{ route($routePath .'.store') }}">
        <div class="flex flex-col">
            <div class="-m-1.5 overflow-x-auto">
                <div class="p-1.5 min-w-full inline-block align-middle">
                    <div class="card">
                        <div class="card-heading">
                            @csrf
                            <div>
                                <h2 class="text-xl font-semibold text-gray-800 dark:text-gray-200">
                                    {{ __($translatePrefix . '.create.title') }}
                                </h2>
                                <p class="text-sm text-gray-600 dark:text-gray-400">
                                    {{ __($translatePrefix. '.create.subheading') }}
                                </p>
                            </div>
                            <div class="mt-4 flex items-center space-x-4 sm:mt-0">
                                <button class="btn btn-primary">
                                    {{ __('admin.create') }}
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
                                @include('admin/shared/input', ['name' => 'frequency_hours', 'type' => 'number', 'label' => __($translatePrefix . '.frequency_hours'), 'value' => old('frequency_hours', $item->frequency_hours ?? 24)])
                            </div>
                            <div>
                                @include('admin/shared/input', ['name' => 'retention_days', 'type' => 'number', 'label' => __($translatePrefix . '.retention_days'), 'value' => old('retention_days', $item->retention_days ?? 7)])
                            </div>
                            <div class="col-span-2">
                                @include('admin/shared/checkbox', ['name' => 'enabled', 'label' => __($translatePrefix . '.enabled'), 'checked' => old('enabled', $item->enabled ?? true)])
                            </div>
                        </div>

                        @include('backup_admin::providers.configuration')
                    </div>
                </div>
            </div>
        </div>
    </form>
</div>
@endsection