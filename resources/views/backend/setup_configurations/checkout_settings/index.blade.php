@extends('backend.layouts.app')

@php
    $mc = \App\Services\MinimalCheckout::class;
    $rateMode = get_setting('shipping_type') != 'area_wise_shipping' ? 'other' : $mc::rateMode();
    $zoneCities = $mc::zoneCityIds();
    $zoneAreas = $mc::zoneAreaIds();
    $bd = \App\Models\Country::where('code', 'BD')->first();
    $bdDistricts = $bd ? \App\Models\City::where('country_id', $bd->id)->where('status', 1)->count() : 0;
@endphp

@section('content')
<div class="row">
    <div class="col-xl-10 mx-auto">
        <div class="aiz-titlebar mt-2 mb-3">
            <h1 class="h3">{{ translate('Checkout & Delivery Charge') }}</h1>
            <p class="text-muted mb-0">{{ translate('A short one-page checkout for Bangladesh: name, mobile, district, address, payment.') }}</p>
        </div>

        @if ($errors->any())
            <div class="alert alert-danger">
                @foreach ($errors->all() as $error) <div>{{ $error }}</div> @endforeach
            </div>
        @endif

        <!-- Bangladesh locations -->
        <div class="card">
            <div class="card-header">
                <h5 class="mb-0 h6">{{ translate('Bangladesh delivery locations') }}</h5>
                <span class="badge badge-inline {{ $bdDistricts >= 64 ? 'badge-success' : 'badge-warning' }}">
                    {{ $bdDistricts }} / 64 {{ translate('districts active') }}
                </span>
            </div>
            <div class="card-body">
                <p class="fs-13 text-muted">
                    {{ translate('Adds all 64 districts (with Bangla names) so customers pick their district at checkout. Thanas / areas are optional: add them under a district on the') }}
                    <a href="{{ route('areas.index') }}">{{ translate('Shipping Areas') }}</a> {{ translate('page when you need area-level rates. Running it again is safe.') }}
                </p>
                <form action="{{ route('checkout_settings.bd_setup') }}" method="POST" class="d-flex flex-wrap align-items-center">
                    @csrf
                    <label class="aiz-checkbox mr-4 mb-2">
                        <input type="checkbox" name="exclusive" value="1" checked>
                        <span class="aiz-square-check"></span>
                        <span class="fs-13">{{ translate('Deliver only inside Bangladesh (switch off other countries)') }}</span>
                    </label>
                    <label class="aiz-checkbox mr-4 mb-2">
                        <input type="checkbox" name="defaults" value="1" {{ get_setting('minimal_checkout') == 1 ? '' : 'checked' }}>
                        <span class="aiz-square-check"></span>
                        <span class="fs-13">{{ translate('Also apply the recommended checkout settings below') }}</span>
                    </label>
                    <button type="submit" class="btn btn-sm btn-soft-primary mb-2"
                        onclick="return confirm('{{ translate('Set up Bangladesh districts now?') }}')">{{ translate('Set up Bangladesh') }}</button>
                </form>
            </div>
        </div>

        <!-- Checkout -->
        <div class="card">
            <div class="card-header"><h5 class="mb-0 h6">{{ translate('Checkout page') }}</h5></div>
            <form action="{{ route('checkout_settings.update') }}" method="POST">
                @csrf
                <input type="hidden" name="section" value="checkout">
                <div class="card-body">
                    <div class="form-group row align-items-center">
                        <label class="col-md-4 col-form-label">{{ translate('One-page minimal checkout') }}</label>
                        <div class="col-md-8">
                            <label class="aiz-switch aiz-switch-success mb-0">
                                <input type="checkbox" name="minimal_checkout" value="1" @if (get_setting('minimal_checkout') == 1) checked @endif>
                                <span class="slider round"></span>
                            </label>
                            <small class="d-block text-muted">{{ translate('Off = the original three-step checkout. On = one screen; billing address is switched off.') }}</small>
                        </div>
                    </div>
                    <div class="form-group row align-items-center">
                        <label class="col-md-4 col-form-label">{{ translate('Guest checkout (no account needed)') }}</label>
                        <div class="col-md-8">
                            <label class="aiz-switch aiz-switch-success mb-0">
                                <input type="checkbox" name="guest_checkout_activation" value="1" @if (get_setting('guest_checkout_activation') == 1) checked @endif>
                                <span class="slider round"></span>
                            </label>
                            <small class="d-block text-muted">{{ translate('A customer account is created from the mobile number when the order is placed.') }}</small>
                        </div>
                    </div>
                    <div class="form-group row">
                        <label class="col-md-4 col-form-label">{{ translate('Email field for guests') }}</label>
                        <div class="col-md-8">
                            <select class="form-control aiz-selectpicker" name="checkout_email_field">
                                @foreach (['optional' => translate('Optional'), 'required' => translate('Required'), 'hidden' => translate('Hidden')] as $value => $label)
                                    <option value="{{ $value }}" @if ($mc::emailMode() == $value) selected @endif>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div class="text-right"><button type="submit" class="btn btn-primary">{{ translate('Save') }}</button></div>
                </div>
            </form>
        </div>

        <!-- Delivery charge -->
        <div class="card">
            <div class="card-header"><h5 class="mb-0 h6">{{ translate('Delivery charge') }}</h5></div>
            <form action="{{ route('checkout_settings.update') }}" method="POST">
                @csrf
                <input type="hidden" name="section" value="delivery">
                <div class="card-body">
                    <p class="fs-13 text-muted">{{ translate('Charged once per seller parcel. The customer sees it as soon as they pick their district.') }}</p>

                    <div class="row gutters-10 mb-3">
                        @foreach ([
                            'dhaka_zone' => [translate('Inside / outside Dhaka'), translate('Two rates. You choose which districts or thanas count as inside Dhaka.')],
                            'area_rates' => [translate('District-wise rates'), translate('Each district has its own rate; a thana with its own rate overrides its district.')],
                            'other' => [translate('Another shipping method'), translate('Flat rate, product-wise, seller-wise or carrier, from Select Shipping Method.')],
                        ] as $value => [$title, $help])
                            <div class="col-md-4">
                                <label class="aiz-megabox d-block mb-2 h-100">
                                    <input type="radio" name="area_shipping_rate_mode" value="{{ $value }}" @if ($rateMode == $value) checked @endif>
                                    <span class="d-block aiz-megabox-elem p-3 h-100">
                                        <span class="d-block fw-700 mb-1">{{ $title }}</span>
                                        <span class="d-block fs-12 text-muted">{{ $help }}</span>
                                    </span>
                                </label>
                            </div>
                        @endforeach
                    </div>

                    <!-- Inside / outside Dhaka -->
                    <div class="mc-mode-panel border rounded p-3 mb-3" data-mode="dhaka_zone">
                        <div class="form-row">
                            <div class="form-group col-md-6">
                                <label>{{ translate('Inside Dhaka charge') }}</label>
                                <input type="number" step="0.01" min="0" class="form-control" name="dhaka_zone_inside_cost" value="{{ get_setting('dhaka_zone_inside_cost', 60) }}">
                            </div>
                            <div class="form-group col-md-6">
                                <label>{{ translate('Outside Dhaka charge') }}</label>
                                <input type="number" step="0.01" min="0" class="form-control" name="dhaka_zone_outside_cost" value="{{ get_setting('dhaka_zone_outside_cost', 120) }}">
                            </div>
                        </div>
                        <div class="form-group">
                            <label>{{ translate('Districts counted as inside Dhaka') }}</label>
                            <select class="form-control aiz-selectpicker" name="dhaka_zone_city_ids[]" multiple data-live-search="true" data-selected-text-format="count > 6">
                                @foreach ($districts as $district)
                                    <option value="{{ $district->id }}" @if (in_array($district->id, $zoneCities)) selected @endif>{{ $district->name }}</option>
                                @endforeach
                            </select>
                            <small class="text-muted">{{ translate('Every thana of these districts is inside Dhaka.') }}</small>
                        </div>
                        <div class="form-group mb-0">
                            <label>{{ translate('Extra thanas / areas counted as inside Dhaka') }}</label>
                            <select class="form-control aiz-selectpicker" name="dhaka_zone_area_ids[]" multiple data-live-search="true" data-selected-text-format="count > 6"
                                @if ($areas->isEmpty()) disabled title="{{ translate('No thanas / areas added yet') }}" @endif>
                                @foreach ($areas as $area)
                                    <option value="{{ $area->id }}" @if (in_array($area->id, $zoneAreas)) selected @endif>{{ $area->name }} ({{ optional($area->city)->name }})</option>
                                @endforeach
                            </select>
                            <small class="text-muted">{{ translate('For example only Dhaka city thanas: leave Dhaka district out above and pick its city thanas here.') }}</small>
                        </div>
                    </div>

                    <!-- District-wise -->
                    <div class="mc-mode-panel border rounded p-3 mb-3" data-mode="area_rates">
                        <div class="d-flex flex-wrap align-items-center mb-2">
                            <span class="fs-13 mr-2">{{ translate('Set every district to') }}</span>
                            <input type="number" step="0.01" min="0" class="form-control form-control-sm w-120px mr-2" id="mc-all-rate">
                            <button type="button" class="btn btn-sm btn-soft-secondary mr-3" onclick="$('.mc-district-cost').val($('#mc-all-rate').val())">{{ translate('Apply') }}</button>
                            <input type="text" class="form-control form-control-sm w-200px" placeholder="{{ translate('Search district') }}"
                                onkeyup="var q=this.value.toLowerCase(); $('.mc-district-row').each(function(){ $(this).toggle($(this).data('name').indexOf(q) > -1); })">
                        </div>
                        <div class="row" style="max-height: 420px; overflow-y: auto;">
                            @forelse ($districts as $district)
                                <div class="col-md-6 col-xl-4 mc-district-row" data-name="{{ strtolower($district->name) }}">
                                    <div class="input-group input-group-sm mb-2">
                                        <div class="input-group-prepend"><span class="input-group-text w-130px text-truncate">{{ $district->name }}</span></div>
                                        <input type="number" step="0.01" min="0" class="form-control mc-district-cost" name="district_cost[{{ $district->id }}]" value="{{ $district->cost + 0 }}">
                                    </div>
                                </div>
                            @empty
                                <div class="col-12 text-muted fs-13">{{ translate('No active districts yet. Use "Set up Bangladesh" above.') }}</div>
                            @endforelse
                        </div>
                        <small class="text-muted">{{ translate('Thana / area rates are set on the') }} <a href="{{ route('areas.index') }}">{{ translate('Shipping Areas') }}</a> {{ translate('page (0 = use the district rate).') }}</small>
                    </div>

                    <div class="mc-mode-panel border rounded p-3 mb-3" data-mode="other">
                        <span class="fs-13">{{ translate('Current shipping method') }}: <strong>{{ translate(ucwords(str_replace('_', ' ', (string) get_setting('shipping_type')))) }}</strong>.</span>
                        <a href="{{ route('shipping_configuration.shipping_method') }}" class="fs-13 ml-1">{{ translate('Change it on Select Shipping Method') }}</a>
                    </div>

                    <div class="text-right"><button type="submit" class="btn btn-primary">{{ translate('Save') }}</button></div>
                </div>
            </form>
        </div>

        @if ($canPayments)
            <!-- Payment -->
            <div class="card">
                <div class="card-header"><h5 class="mb-0 h6">{{ translate('Payment methods') }}</h5></div>
                <form action="{{ route('checkout_settings.update') }}" method="POST">
                    @csrf
                    <input type="hidden" name="section" value="payment">
                    <div class="card-body">
                        <div class="form-group row align-items-center">
                            <label class="col-md-4 col-form-label">{{ translate('Cash on Delivery') }}</label>
                            <div class="col-md-8">
                                <label class="aiz-switch aiz-switch-success mb-0">
                                    <input type="checkbox" name="cash_payment" value="1" @if (get_setting('cash_payment') == 1) checked @endif>
                                    <span class="slider round"></span>
                                </label>
                                <small class="d-block text-muted">{{ translate('Shown first and pre-selected at checkout.') }}</small>
                            </div>
                        </div>
                        <hr>
                        <p class="fs-13 text-muted">{{ translate('Manual mobile payment: the customer sends money to your number and types the Transaction ID. The order is saved as unpaid until you confirm the payment in the order details.') }}</p>
                        @foreach (\App\Services\MinimalCheckout::MANUAL_WALLETS as $key => $label)
                            <div class="border rounded p-3 mb-3">
                                <div class="d-flex align-items-center mb-2">
                                    <label class="aiz-switch aiz-switch-success mb-0 mr-2">
                                        <input type="checkbox" name="manual_wallet_{{ $key }}_status" value="1" @if (old("manual_wallet_{$key}_status", get_setting("manual_wallet_{$key}_status")) == 1) checked @endif>
                                        <span class="slider round"></span>
                                    </label>
                                    <span class="fw-700">{{ $label }}</span>
                                </div>
                                <div class="form-row">
                                    <div class="form-group col-md-6 mb-2">
                                        <label class="fs-12">{{ translate('Account number') }}</label>
                                        <input type="tel" class="form-control" name="manual_wallet_{{ $key }}_number" placeholder="01XXXXXXXXX"
                                            value="{{ old("manual_wallet_{$key}_number", get_setting("manual_wallet_{$key}_number")) }}">
                                    </div>
                                    <div class="form-group col-md-6 mb-2">
                                        <label class="fs-12">{{ translate('Account type') }}</label>
                                        <select class="form-control aiz-selectpicker" name="manual_wallet_{{ $key }}_account_type">
                                            @foreach (['Personal', 'Merchant', 'Agent'] as $type)
                                                <option value="{{ $type }}" @if (get_setting("manual_wallet_{$key}_account_type", 'Personal') == $type) selected @endif>{{ translate($type) }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>
                                <div class="form-group mb-0">
                                    <label class="fs-12">{{ translate('Extra instructions (optional)') }}</label>
                                    <textarea class="form-control" rows="2" name="manual_wallet_{{ $key }}_instructions"
                                        placeholder="{{ translate('E.g. add your order phone number as reference') }}">{{ old("manual_wallet_{$key}_instructions", get_setting("manual_wallet_{$key}_instructions")) }}</textarea>
                                </div>
                            </div>
                        @endforeach
                        <div class="text-right"><button type="submit" class="btn btn-primary">{{ translate('Save') }}</button></div>
                    </div>
                </form>
            </div>

            <!-- Cash on delivery verification -->
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0 h6">{{ translate('Cash on delivery: verify mobile number by SMS code') }}</h5>
                    @if (\App\Services\MinimalCheckout::codOtpEnabled())
                        <span class="badge badge-inline badge-success">{{ translate('Active') }}</span>
                    @elseif (get_setting('cod_otp_verification') == 1)
                        <span class="badge badge-inline badge-warning">{{ translate('On, but no SMS gateway') }}</span>
                    @endif
                </div>
                <form action="{{ route('checkout_settings.update') }}" method="POST">
                    @csrf
                    <input type="hidden" name="section" value="sms">
                    <div class="card-body">
                        <div class="form-group row align-items-center">
                            <label class="col-md-4 col-form-label">{{ translate('Ask for an SMS code before a COD order') }}</label>
                            <div class="col-md-8">
                                <label class="aiz-switch aiz-switch-success mb-0">
                                    <input type="checkbox" name="cod_otp_verification" value="1" @if (get_setting('cod_otp_verification') == 1) checked @endif>
                                    <span class="slider round"></span>
                                </label>
                                <small class="d-block text-muted">{{ translate('Cuts fake orders. A 4-digit code is sent to the order phone; it works only while an SMS gateway is set up below.') }}</small>
                            </div>
                        </div>
                        <hr>
                        <h6 class="fs-14 fw-700">{{ translate('SMS gateway (HTTP API)') }}</h6>
                        <p class="fs-12 text-muted">
                            {{ translate('Works with most Bangladeshi SMS providers. Use these placeholders in the URL or body') }}:
                            <code>{phone}</code> (8801XXXXXXXXX), <code>{phone_local}</code> (01XXXXXXXXX), <code>{message}</code>.
                            {{ translate('Example') }}: <code>https://bulksmsbd.net/api/smsapi?api_key=KEY&amp;type=text&amp;number={phone}&amp;senderid=ID&amp;message={message}</code>
                        </p>
                        <div class="form-group row align-items-center">
                            <label class="col-md-4 col-form-label">{{ translate('Use this gateway') }}</label>
                            <div class="col-md-8">
                                <label class="aiz-switch aiz-switch-success mb-0">
                                    <input type="checkbox" name="sms_http_status" value="1" @if (get_setting('sms_http_status') == 1) checked @endif>
                                    <span class="slider round"></span>
                                </label>
                            </div>
                        </div>
                        <div class="form-group row">
                            <label class="col-md-4 col-form-label">{{ translate('Method') }}</label>
                            <div class="col-md-8">
                                <select class="form-control aiz-selectpicker" name="sms_http_method">
                                    @foreach (['GET', 'POST'] as $method)
                                        <option value="{{ $method }}" @if (get_setting('sms_http_method', 'GET') == $method) selected @endif>{{ $method }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <div class="form-group row">
                            <label class="col-md-4 col-form-label">{{ translate('URL') }}</label>
                            <div class="col-md-8">
                                <input type="text" class="form-control" name="sms_http_url" value="{{ get_setting('sms_http_url') }}" placeholder="https://...">
                            </div>
                        </div>
                        <div class="form-group row">
                            <label class="col-md-4 col-form-label">{{ translate('POST body (form fields)') }}</label>
                            <div class="col-md-8">
                                <input type="text" class="form-control" name="sms_http_body" value="{{ get_setting('sms_http_body') }}"
                                    placeholder="api_key=KEY&senderid=ID&number={phone}&message={message}">
                            </div>
                        </div>
                        <div class="form-group row">
                            <label class="col-md-4 col-form-label">{{ translate('Success text in the reply (optional)') }}</label>
                            <div class="col-md-8">
                                <input type="text" class="form-control" name="sms_http_success_text" value="{{ get_setting('sms_http_success_text') }}" placeholder="202">
                                <small class="text-muted">{{ translate('If set, the SMS counts as sent only when the gateway reply contains this text.') }}</small>
                            </div>
                        </div>
                        <div class="text-right"><button type="submit" class="btn btn-primary">{{ translate('Save') }}</button></div>
                    </div>
                </form>
                <div class="card-footer">
                    <form action="{{ route('checkout_settings.test_sms') }}" method="POST" class="form-inline">
                        @csrf
                        <input type="tel" name="phone" class="form-control form-control-sm mr-2" placeholder="01XXXXXXXXX" required>
                        <button type="submit" class="btn btn-sm btn-soft-secondary">{{ translate('Send test SMS') }}</button>
                    </form>
                </div>
            </div>
        @endif
    </div>
</div>
@endsection

@section('script')
<script>
    function mcShowModePanel() {
        var mode = $('input[name="area_shipping_rate_mode"]:checked').val();
        $('.mc-mode-panel').each(function () { $(this).toggleClass('d-none', $(this).data('mode') !== mode); });
    }
    $('input[name="area_shipping_rate_mode"]').on('change', mcShowModePanel);
    $(document).ready(mcShowModePanel);
</script>
@endsection
