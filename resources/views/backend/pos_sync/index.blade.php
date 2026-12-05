@extends('backend.layouts.app')

@section('content')

<div class="aiz-titlebar text-left mt-2 mb-3">
    <h1 class="h3">{{ translate('POS Sync Clients') }}</h1>
    <p class="text-muted mb-0">
        {{ translate('Each POS business (the admin or one seller) gets its own key and secret. A client can only sync the products and orders of its owner.') }}
    </p>
</div>

@if (!config('sync.enabled'))
    <div class="alert alert-warning">
        {{ translate('The sync API is disabled. Set SYNC_ENABLED=true in .env to let POS businesses connect.') }}
    </div>
@endif

@if (session('sync_new_secret'))
    @php($new = session('sync_new_secret'))
    <div class="alert alert-success">
        <h6 class="mb-2">{{ translate('Credentials for') }} "{{ $new['name'] }}"</h6>
        <p class="mb-1">{{ translate('Enter these in the POS business under EcomSync → Settings. The secret is shown only this once.') }}</p>
        <div class="mb-1"><strong>{{ translate('Store URL') }}:</strong> <code>{{ config('app.url') }}</code></div>
        <div class="mb-1"><strong>{{ translate('Key') }}:</strong> <code class="user-select-all">{{ $new['key'] }}</code></div>
        <div><strong>{{ translate('Secret') }}:</strong> <code class="user-select-all">{{ $new['secret'] }}</code></div>
    </div>
@endif

<div class="row">
    <div class="col-lg-4">
        <div class="card">
            <div class="card-header">
                <h5 class="mb-0 h6">{{ translate('New sync client') }}</h5>
            </div>
            <div class="card-body">
                <form action="{{ route('pos_sync.store') }}" method="POST">
                    @csrf
                    <div class="form-group">
                        <label>{{ translate('Owner') }}</label>
                        <select name="owner_user_id" class="form-control aiz-selectpicker" data-live-search="true" required>
                            @if ($admin)
                                <option value="{{ $admin->id }}">{{ translate('Admin') }} ({{ $admin->name }})</option>
                            @endif
                            @foreach ($sellers as $seller)
                                <option value="{{ $seller->id }}" @selected(old('owner_user_id') == $seller->id)>
                                    {{ translate('Seller') }}: {{ optional($seller->shop)->name ?: $seller->name }} ({{ $seller->email }})
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group">
                        <label>{{ translate('Name') }}</label>
                        <input type="text" name="name" class="form-control" value="{{ old('name') }}" placeholder="{{ translate('e.g. Head office POS') }}" required>
                    </div>
                    <div class="form-group">
                        <label>{{ translate('POS ping URL') }} <small class="text-muted">({{ translate('optional') }})</small></label>
                        <input type="url" name="pos_webhook_url" class="form-control" value="{{ old('pos_webhook_url') }}" placeholder="https://pos.example.com/api/ecomsync/v1/ping">
                        <small class="text-muted">{{ translate('Shown on the POS EcomSync settings page. Lets the store notify the POS right away.') }}</small>
                    </div>
                    <div class="form-group">
                        <label>{{ translate('Allowed IPs') }} <small class="text-muted">({{ translate('optional') }})</small></label>
                        <input type="text" name="allowed_ips" class="form-control" value="{{ old('allowed_ips') }}" placeholder="203.0.113.10, 198.51.100.0/24">
                        <small class="text-muted">{{ translate('Leave empty to accept any IP. Comma separated, CIDR ranges allowed.') }}</small>
                    </div>
                    @if ($errors->any())
                        <div class="alert alert-danger py-2">
                            @foreach ($errors->all() as $error)
                                <div>{{ $error }}</div>
                            @endforeach
                        </div>
                    @endif
                    <button type="submit" class="btn btn-primary btn-sm">{{ translate('Create client') }}</button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="card">
            <div class="card-header">
                <h5 class="mb-0 h6">{{ translate('Sync clients') }}</h5>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                <table class="table mb-0">
                    <thead>
                        <tr>
                            <th>{{ translate('Name') }}</th>
                            <th>{{ translate('Owner') }}</th>
                            <th data-breakpoints="md">{{ translate('Key') }}</th>
                            <th>{{ translate('Status') }}</th>
                            <th data-breakpoints="md">{{ translate('Last seen') }}</th>
                            <th class="text-right">{{ translate('Options') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($clients as $client)
                            <tr>
                                <td>{{ $client->name }}</td>
                                <td>
                                    @if (optional($client->owner)->user_type === 'admin')
                                        <span class="badge badge-inline badge-info">{{ translate('Admin') }}</span>
                                    @else
                                        {{ optional(optional($client->owner)->shop)->name ?: optional($client->owner)->name ?: translate('Deleted user') }}
                                    @endif
                                </td>
                                <td><code>{{ $client->key }}</code></td>
                                <td>
                                    @if ($client->isUsable())
                                        <span class="badge badge-inline badge-success">{{ translate('Active') }}</span>
                                    @else
                                        <span class="badge badge-inline badge-danger">{{ translate('Revoked') }}</span>
                                    @endif
                                </td>
                                <td>
                                    {{ $client->last_seen_at ? $client->last_seen_at->diffForHumans() : translate('Never') }}
                                    @if ($client->last_seen_ip)
                                        <br><small class="text-muted">{{ $client->last_seen_ip }}</small>
                                    @endif
                                </td>
                                <td class="text-right">
                                    <button type="button" class="btn btn-soft-primary btn-icon btn-circle btn-sm" data-toggle="collapse" data-target="#sync-client-edit-{{ $client->id }}" title="{{ translate('Edit') }}">
                                        <i class="las la-edit"></i>
                                    </button>
                                    @if ($client->pos_webhook_url)
                                        <form action="{{ route('pos_sync.test_ping', $client->id) }}" method="POST" class="d-inline">
                                            @csrf
                                            <button type="submit" class="btn btn-soft-info btn-icon btn-circle btn-sm" title="{{ translate('Send test ping') }}"><i class="las la-satellite-dish"></i></button>
                                        </form>
                                    @endif
                                    <form action="{{ route('pos_sync.rotate', $client->id) }}" method="POST" class="d-inline" onsubmit="return confirm('{{ translate('Rotate the secret? The POS business stops syncing until you enter the new secret there.') }}')">
                                        @csrf
                                        <button type="submit" class="btn btn-soft-warning btn-icon btn-circle btn-sm" title="{{ translate('Rotate secret') }}"><i class="las la-sync"></i></button>
                                    </form>
                                    @if ($client->isUsable())
                                        <form action="{{ route('pos_sync.revoke', $client->id) }}" method="POST" class="d-inline" onsubmit="return confirm('{{ translate('Revoke this client? The POS business stops syncing immediately.') }}')">
                                            @csrf
                                            <button type="submit" class="btn btn-soft-danger btn-icon btn-circle btn-sm" title="{{ translate('Revoke') }}"><i class="las la-ban"></i></button>
                                        </form>
                                    @else
                                        <form action="{{ route('pos_sync.activate', $client->id) }}" method="POST" class="d-inline">
                                            @csrf
                                            <button type="submit" class="btn btn-soft-success btn-icon btn-circle btn-sm" title="{{ translate('Activate') }}"><i class="las la-check"></i></button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                            <tr class="collapse" id="sync-client-edit-{{ $client->id }}">
                                <td colspan="6">
                                    <form action="{{ route('pos_sync.update', $client->id) }}" method="POST" class="form-row align-items-end">
                                        @csrf
                                        <div class="col-md-3 form-group mb-2">
                                            <label class="small">{{ translate('Name') }}</label>
                                            <input type="text" name="name" class="form-control form-control-sm" value="{{ $client->name }}" required>
                                        </div>
                                        <div class="col-md-4 form-group mb-2">
                                            <label class="small">{{ translate('POS ping URL') }}</label>
                                            <input type="url" name="pos_webhook_url" class="form-control form-control-sm" value="{{ $client->pos_webhook_url }}">
                                        </div>
                                        <div class="col-md-3 form-group mb-2">
                                            <label class="small">{{ translate('Allowed IPs') }}</label>
                                            <input type="text" name="allowed_ips" class="form-control form-control-sm" value="{{ implode(', ', (array) $client->allowed_ips) }}">
                                        </div>
                                        <div class="col-md-2 form-group mb-2">
                                            <button type="submit" class="btn btn-primary btn-sm btn-block">{{ translate('Save') }}</button>
                                        </div>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="text-center text-muted">{{ translate('No sync clients yet.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
                </div>
                <div class="aiz-pagination">
                    {{ $clients->links() }}
                </div>
            </div>
        </div>
    </div>
</div>

@endsection
