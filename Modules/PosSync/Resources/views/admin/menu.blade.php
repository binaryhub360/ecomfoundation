{{-- Setup & Configurations entry, drawn by the admin sidebar's module slot. --}}
@can('manage_pos_sync')
    <li class="aiz-side-nav-item">
        <a href="{{ route('pos_sync.index') }}" class="aiz-side-nav-link {{ areActiveRoutes(['pos_sync.index']) }}">
            <span class="aiz-side-nav-text"
                style="color: {{ get_setting('navbar_text_color') }}">{{ translate('POS Sync Clients') }}</span>
        </a>
    </li>
@endcan
