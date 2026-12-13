@extends('frontend.layouts.app')

{{--
    One-page, phone-first checkout (Admin > Setup > Checkout Settings).
    Address -> payment -> confirm, with the delivery charge worked out from
    the district as soon as it is chosen. CheckoutController@checkout
    validates everything again on the server.
--}}

@php

    $user = Auth::user();
    $activeCountries = get_active_countries();
    $singleCountry = $activeCountries->count() == 1 ? $activeCountries->first() : null;
    $districts = $singleCountry
        ? \App\Models\City::where('status', 1)->where('country_id', $singleCountry->id)->orderBy('name')->get()
        : collect();
    $emailMode = \App\Services\MinimalCheckout::emailMode();
    $addresses = $user ? $user->addresses()->with(['city', 'area'])->get() : collect();
    $addressMode = old('address_mode', ($user && $addresses->count()) ? 'saved' : 'new');
    $selectedAddressId = old('address_id', $address_id);
    $codAvailable = \App\Services\MinimalCheckout::codAvailable($carts);
    $wallets = \App\Services\MinimalCheckout::manualWallets();
    $onlineMethods = get_activate_payment_methods();
    $offlineMethods = ($user && addon_is_activated('offline_payment')) ? get_all_manual_payment_methods() : collect();
    $codBlockers = $codAvailable ? [] : \App\Services\MinimalCheckout::codBlockers($carts);
    $walletPay = $user && get_setting('wallet_system') == 1 && $user->balance >= $total;
    $hasPaymentOption = $codAvailable || count($wallets) || $onlineMethods->count() || $offlineMethods->count() || $walletPay;
    $defaultPayment = old('payment_option', $codAvailable ? 'cash_on_delivery'
        : (count($wallets) ? array_key_first($wallets) : optional($onlineMethods->first())->name));
    $showDeliveryChoice = get_setting('shipping_type') == 'carrier_wise_shipping'
        || (get_setting('pickup_point') == 1 && count(get_all_pickup_points()) > 0);
    $codOtp = \App\Services\MinimalCheckout::codOtpEnabled();
    $verifiedPhone = \App\Services\MinimalCheckout::localPhone(session('checkout_cod_otp.verified'));
    $initialShipping = collect($carts)->sum('shipping_cost');
    $initialZone = \App\Services\MinimalCheckout::zoneLabel($shipping_info);
@endphp

@section('content')
<section class="my-3 my-lg-4 gry-bg mc-checkout">
    <div class="container">
        <div class="row">
            <div class="col-lg-7 col-xl-7">
                <form class="form-default" action="{{ route('payment.checkout') }}" method="POST" id="checkout-form" novalidate>
                    @csrf

                    @if ($errors->any())
                        <div class="alert alert-danger rounded-0 mb-3">
                            @foreach ($errors->all() as $error)
                                <div>{{ $error }}</div>
                            @endforeach
                        </div>
                    @endif

                    <!-- 1. Delivery address -->
                    <div class="card rounded-0 border shadow-none mb-3">
                        <div class="card-body p-3 p-md-4">
                            <h2 class="fs-17 fw-700 mb-3"><span class="mc-step">1</span>{{ translate('Delivery address') }}</h2>

                            @if ($user && $addresses->count())
                                <div class="mc-saved-addresses">
                                    @foreach ($addresses as $address)
                                        <label class="aiz-megabox d-block mb-2">
                                            <input type="radio" name="address_choice" value="{{ $address->id }}"
                                                data-mode="saved"
                                                @if ($addressMode == 'saved' && $selectedAddressId == $address->id) checked @endif>
                                            <span class="d-flex p-3 aiz-megabox-elem rounded-0">
                                                <span class="aiz-rounded-check flex-shrink-0 mt-1"></span>
                                                <span class="flex-grow-1 pl-3 fs-14">
                                                    <span class="d-block fw-600">{{ $address->address }}</span>
                                                    <span class="d-block text-secondary">
                                                        {{ optional($address->area)->name ? $address->area->name . ', ' : '' }}{{ optional($address->city)->name }}
                                                        &middot; {{ \App\Services\MinimalCheckout::localPhone($address->phone) }}
                                                    </span>
                                                </span>
                                            </span>
                                        </label>
                                    @endforeach
                                    <label class="aiz-megabox d-block mb-2">
                                        <input type="radio" name="address_choice" value="new" data-mode="new" @if ($addressMode == 'new') checked @endif>
                                        <span class="d-flex p-3 aiz-megabox-elem rounded-0">
                                            <span class="aiz-rounded-check flex-shrink-0 mt-1"></span>
                                            <span class="flex-grow-1 pl-3 fs-14 fw-600">+ {{ translate('Deliver to a new address') }}</span>
                                        </span>
                                    </label>
                                </div>
                            @endif

                            <input type="hidden" name="address_mode" id="address_mode" value="{{ $addressMode }}">
                            <input type="hidden" name="address_id" id="address_id" value="{{ $addressMode == 'saved' ? $selectedAddressId : '' }}">

                            <div id="new-address-fields" class="{{ $addressMode == 'new' ? '' : 'd-none' }} {{ ($user && $addresses->count()) ? 'mt-3' : '' }}">
                                @guest
                                    <div class="form-group mb-3">
                                        <label class="fs-14 fw-600 mb-1" for="mc-name">{{ translate('Your name') }} <span class="text-danger">*</span></label>
                                        <input type="text" id="mc-name" name="name" class="form-control rounded-0" value="{{ old('name') }}"
                                            autocomplete="name" maxlength="191" data-mc-required>
                                    </div>
                                @endguest

                                <div class="form-group mb-3">
                                    <label class="fs-14 fw-600 mb-1" for="mc-phone">{{ translate('Mobile number') }} <span class="text-danger">*</span></label>
                                    <input type="tel" id="mc-phone" name="phone" class="form-control rounded-0" inputmode="tel"
                                        autocomplete="tel" placeholder="01XXXXXXXXX" maxlength="20"
                                        value="{{ old('phone', $user ? \App\Services\MinimalCheckout::localPhone($user->phone) : '') }}" data-mc-required>
                                    <small class="text-secondary">{{ translate('Our delivery agent will call this number.') }}</small>
                                </div>

                                @guest
                                    @if ($emailMode != 'hidden')
                                        <div class="form-group mb-3">
                                            <label class="fs-14 fw-600 mb-1" for="mc-email">
                                                {{ translate('Email') }}
                                                @if ($emailMode == 'required') <span class="text-danger">*</span>
                                                @else <span class="text-secondary fw-400">({{ translate('optional') }})</span> @endif
                                            </label>
                                            <input type="email" id="mc-email" name="email" class="form-control rounded-0" value="{{ old('email') }}"
                                                autocomplete="email" maxlength="191" @if ($emailMode == 'required') data-mc-required @endif>
                                        </div>
                                    @endif
                                @endguest

                                @if (!$singleCountry)
                                    <div class="form-group mb-3">
                                        <label class="fs-14 fw-600 mb-1">{{ translate('Country') }} <span class="text-danger">*</span></label>
                                        <select class="form-control aiz-selectpicker rounded-0" data-live-search="true" id="mc-country">
                                            <option value="">{{ translate('Select your country') }}</option>
                                            @foreach ($activeCountries as $country)
                                                <option value="{{ $country->id }}">{{ $country->name }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                @endif

                                <div class="form-row">
                                    <div class="form-group col-md-12 mb-3" id="mc-city-group">
                                        <label class="fs-14 fw-600 mb-1" for="mc-city">{{ translate('District') }} <span class="text-danger">*</span></label>
                                        <select class="form-control aiz-selectpicker rounded-0" data-live-search="true" name="city_id" id="mc-city"
                                            title="{{ translate('Select district') }}" data-mc-required>
                                            @foreach ($districts as $district)
                                                <option value="{{ $district->id }}" @if (old('city_id') == $district->id) selected @endif>{{ $district->getTranslation('name') }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="form-group col-md-6 mb-3 d-none" id="mc-area-group">
                                        <label class="fs-14 fw-600 mb-1" for="mc-area">{{ translate('Thana / Area') }} <span class="text-danger">*</span></label>
                                        <select class="form-control aiz-selectpicker rounded-0" data-live-search="true" name="area_id" id="mc-area"
                                            title="{{ translate('Select thana / area') }}"></select>
                                    </div>
                                </div>

                                <div class="form-group mb-1">
                                    <label class="fs-14 fw-600 mb-1" for="mc-address">{{ translate('Full address') }} <span class="text-danger">*</span></label>
                                    <textarea id="mc-address" name="address" rows="2" class="form-control rounded-0" maxlength="255"
                                        placeholder="{{ translate('House, road, area / village') }}" autocomplete="street-address" data-mc-required>{{ old('address') }}</textarea>
                                </div>
                            </div>

                            <div class="mc-delivery-line mt-3 p-2 px-3 bg-soft-primary fs-14 {{ $initialZone || $initialShipping > 0 ? '' : 'd-none' }}" id="mc-delivery-line">
                                <i class="las la-truck fs-18 mr-1"></i>
                                {{ translate('Delivery charge') }}:
                                <span class="fw-700" id="mc-delivery-amount">{{ single_price($initialShipping) }}</span>
                                <span class="text-secondary" id="mc-delivery-zone">{{ $initialZone ? '(' . $initialZone . ')' : '' }}</span>
                            </div>
                        </div>
                    </div>

                    @if ($showDeliveryChoice)
                        <!-- Delivery method (only when pickup points or carriers exist) -->
                        <div class="card rounded-0 border shadow-none mb-3" style="overflow: visible !important;">
                            <div class="card-body p-3 p-md-4" id="delivery_info">
                                <h2 class="fs-17 fw-700 mb-3">{{ translate('Delivery method') }}</h2>
                                @include('frontend.partials.cart.delivery_info', ['carts' => $carts, 'carrier_list' => $carrier_list, 'shipping_info' => $shipping_info])
                            </div>
                        </div>
                    @endif

                    <!-- 2. Payment -->
                    <div class="card rounded-0 border shadow-none mb-3">
                        <div class="card-body p-3 p-md-4">
                            <h2 class="fs-17 fw-700 mb-3"><span class="mc-step">2</span>{{ translate('Payment') }}</h2>

                            @if (count($codBlockers))
                                <div class="alert {{ $hasPaymentOption ? 'alert-warning' : 'alert-danger' }} rounded-0 fs-14 mb-3" id="mc-cod-blocked">
                                    <strong>{{ implode(', ', $codBlockers) }}</strong>
                                    {{ count($codBlockers) == 1 ? translate('is not available for Cash on Delivery.') : translate('are not available for Cash on Delivery.') }}
                                    @if (!$hasPaymentOption)
                                        {{ translate('Remove it from your cart to pay on delivery.') }}
                                    @endif
                                    <a href="{{ route('cart') }}" class="fw-700 d-inline-block">{{ translate('Edit cart') }}</a>
                                </div>
                            @elseif (!$hasPaymentOption)
                                <div class="alert alert-danger rounded-0 fs-14 mb-3" id="mc-cod-blocked">
                                    {{ translate('No payment method is available right now. Please contact us to place your order.') }}
                                </div>
                            @endif

                            @if ($codAvailable)
                                <label class="aiz-megabox d-block mb-2">
                                    <input type="radio" name="payment_option" value="cash_on_delivery" @if ($defaultPayment == 'cash_on_delivery') checked @endif>
                                    <span class="d-flex align-items-center p-3 aiz-megabox-elem rounded-0">
                                        <span class="aiz-rounded-check flex-shrink-0"></span>
                                        <span class="flex-grow-1 pl-3">
                                            <span class="d-block fw-700 fs-14">{{ translate('Cash on Delivery') }}</span>
                                            <span class="d-block fs-12 text-secondary">{{ translate('Pay when you receive the product') }}</span>
                                        </span>
                                        <img src="{{ static_asset('assets/img/cards/cod.png') }}" class="h-30px" alt="">
                                    </span>
                                </label>
                            @endif

                            @foreach ($wallets as $option => $wallet)
                                <label class="aiz-megabox d-block mb-2">
                                    <input type="radio" name="payment_option" value="{{ $option }}" data-wallet="{{ $option }}" @if ($defaultPayment == $option) checked @endif>
                                    <span class="d-flex align-items-center p-3 aiz-megabox-elem rounded-0">
                                        <span class="aiz-rounded-check flex-shrink-0"></span>
                                        <span class="flex-grow-1 pl-3">
                                            <span class="d-block fw-700 fs-14">{{ $wallet['label'] }}</span>
                                            <span class="d-block fs-12 text-secondary">{{ translate('Send money, then enter the Transaction ID') }}</span>
                                        </span>
                                        <img src="{{ static_asset('assets/img/cards/' . $wallet['key'] . '.png') }}" class="h-30px" alt=""
                                            onerror="this.remove()">
                                    </span>
                                </label>
                            @endforeach

                            @foreach ($onlineMethods as $method)
                                <label class="aiz-megabox d-block mb-2">
                                    <input type="radio" name="payment_option" value="{{ $method->name }}" @if ($defaultPayment == $method->name) checked @endif>
                                    <span class="d-flex align-items-center p-3 aiz-megabox-elem rounded-0">
                                        <span class="aiz-rounded-check flex-shrink-0"></span>
                                        <span class="flex-grow-1 pl-3 fw-700 fs-14">{{ ucfirst(translate($method->name)) }}</span>
                                        <img src="{{ static_asset('assets/img/cards/' . $method->name . '.png') }}" class="h-30px" alt="">
                                    </span>
                                </label>
                            @endforeach

                            @foreach ($offlineMethods as $method)
                                <label class="aiz-megabox d-block mb-2">
                                    <input type="radio" name="payment_option" value="{{ $method->heading }}" data-offline="{{ $method->id }}" @if ($defaultPayment == $method->heading) checked @endif>
                                    <span class="d-flex align-items-center p-3 aiz-megabox-elem rounded-0">
                                        <span class="aiz-rounded-check flex-shrink-0"></span>
                                        <span class="flex-grow-1 pl-3 fw-700 fs-14">{{ $method->heading }}</span>
                                        <img src="{{ uploaded_asset($method->photo) }}" class="h-30px" alt="">
                                    </span>
                                </label>
                                <div class="d-none" id="offline_info_{{ $method->id }}">@php echo $method->description @endphp</div>
                            @endforeach

                            <!-- Manual wallet / offline payment details -->
                            <div id="mc-trx-box" class="d-none border p-3 mt-2 bg-white">
                                @foreach ($wallets as $option => $wallet)
                                    <div class="mc-wallet-help d-none fs-14" data-for="{{ $option }}">
                                        <p class="mb-2">
                                            {{ translate('Send') }} <strong class="mc-total-text"></strong>
                                            {{ translate('to our') }} {{ $wallet['label'] }} {{ translate($wallet['account_type']) }} {{ translate('number') }}
                                            <strong class="fs-16 text-nowrap">{{ $wallet['number'] }}</strong>
                                            ({{ $wallet['account_type'] == 'Personal' ? translate('Send Money') : translate('Payment') }})
                                        </p>
                                        @if ($wallet['instructions'])
                                            <div class="text-secondary fs-13 mb-2">{!! nl2br(e($wallet['instructions'])) !!}</div>
                                        @endif
                                    </div>
                                @endforeach
                                <div class="mc-offline-help fs-14 mb-2"></div>
                                <div class="form-row">
                                    <div class="form-group col-sm-6 mb-2">
                                        <label class="fs-13 fw-600 mb-1" for="trx_id">{{ translate('Transaction ID (TrxID)') }} <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control rounded-0" name="trx_id" id="trx_id" maxlength="30"
                                            value="{{ old('trx_id') }}" autocomplete="off" style="text-transform: uppercase">
                                    </div>
                                    <div class="form-group col-sm-6 mb-2 mc-sender-group">
                                        <label class="fs-13 fw-600 mb-1" for="sender_number">{{ translate('Paid from number') }}</label>
                                        <input type="tel" class="form-control rounded-0" name="sender_number" id="sender_number" inputmode="tel"
                                            placeholder="01XXXXXXXXX" maxlength="20" value="{{ old('sender_number') }}">
                                    </div>
                                </div>
                            </div>

                            @if ($user && get_setting('wallet_system') == 1)
                                <div class="fs-13 text-secondary mt-2">
                                    {{ translate('Wallet balance') }}: <span class="fw-700">{{ single_price($user->balance) }}</span>
                                    @if ($user->balance >= $total)
                                        &middot; <a href="javascript:void(0)" class="fw-700" onclick="mcPayWithWallet(this)">{{ translate('Pay with Wallet') }}</a>
                                    @endif
                                </div>
                            @endif
                        </div>
                    </div>

                    <!-- Note -->
                    <div class="mb-3">
                        <a class="fs-14 fw-600 {{ old('additional_info') ? 'd-none' : '' }}" href="javascript:void(0)" id="mc-note-toggle"
                            onclick="$('#mc-note').removeClass('d-none').find('textarea').focus(); $(this).addClass('d-none');">
                            + {{ translate('Add a note for delivery') }}
                        </a>
                        <div id="mc-note" class="{{ old('additional_info') ? '' : 'd-none' }}">
                            <textarea name="additional_info" rows="2" class="form-control rounded-0" maxlength="1000"
                                placeholder="{{ translate('E.g. call before coming, preferred time') }}">{{ old('additional_info') }}</textarea>
                        </div>
                    </div>

                    <!-- Confirm -->
                    <div class="mc-confirm-bar">
                        <button type="button" onclick="mcSubmit(this)" id="submitOrderBtn" @if (!$hasPaymentOption) disabled @endif
                            class="btn btn-primary btn-block fs-16 fw-700 rounded-0 py-3">
                            <span class="btn-text">{{ translate('Confirm Order') }} &middot; <span class="mc-total-text"></span></span>
                            <span class="btn-loader d-none"><i class="las la-spinner la-spin"></i> {{ translate('Processing...') }}</span>
                        </button>
                    </div>
                    <p class="fs-12 text-secondary mt-2 mb-4 text-center">
                        {{ translate('By placing this order you agree to our') }}
                        <a href="{{ route('terms') }}" target="_blank">{{ translate('terms and conditions') }}</a>,
                        <a href="{{ route('returnpolicy') }}" target="_blank">{{ translate('return policy') }}</a> &amp;
                        <a href="{{ route('privacypolicy') }}" target="_blank">{{ translate('privacy policy') }}</a>.
                    </p>
                </form>
            </div>

            <!-- Order summary -->
            <div class="col-lg-5 col-xl-5 mb-4" id="cart_summary">
                @include('frontend.partials.cart.cart_summary', ['proceed' => 0, 'carts' => $carts])
            </div>
        </div>
    </div>
</section>
@endsection

@section('modal')
    @if ($codOtp)
        <div class="modal fade" id="mc-otp-modal" tabindex="-1" role="dialog" aria-labelledby="mc-otp-title" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-sm" role="document">
                <div class="modal-content rounded-0">
                    <div class="modal-header">
                        <h5 class="modal-title fs-16 fw-700" id="mc-otp-title">{{ translate('Verify your mobile number') }}</h5>
                        <button type="button" class="close" data-dismiss="modal" aria-label="{{ translate('Close') }}"><span aria-hidden="true">&times;</span></button>
                    </div>
                    <form id="mc-otp-form" class="modal-body">
                        <p class="fs-14 mb-2" id="mc-otp-message"></p>
                        <input type="text" class="form-control form-control-lg text-center rounded-0 mb-3" id="mc-otp-code"
                            inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="----">
                        <button type="submit" class="btn btn-primary btn-block rounded-0 fw-700">{{ translate('Verify & place order') }}</button>
                        <button type="button" class="btn btn-link btn-block fs-13" id="mc-otp-resend">{{ translate('Send the code again') }}</button>
                    </form>
                </div>
            </div>
        </div>
    @endif
@endsection

@section('script')
<style>
    .mc-step { display: inline-flex; align-items: center; justify-content: center; width: 24px; height: 24px; border-radius: 50%;
        background: var(--primary); color: #fff; font-size: 13px; margin-right: 8px; vertical-align: 2px; }
    .mc-checkout .bootstrap-select .dropdown-menu { max-height: 320px; }
    /* Keep the shopper on the order: no app-style bottom menu over the Confirm bar. */
    .aiz-mobile-bottom-nav { display: none !important; }
    @media (max-width: 991.98px) {
        .mc-confirm-bar { position: sticky; bottom: 0; z-index: 20; background: #fff; padding: 8px 0; margin: 0 -15px; padding-left: 15px; padding-right: 15px;
            box-shadow: 0 -4px 12px rgba(0,0,0,.08); }
    }
</style>
<script type="text/javascript">
    (function () {
        var codOtp = {{ $codOtp ? 'true' : 'false' }};
        var verifiedPhone = @json($verifiedPhone);
        var singleCountryId = @json(optional($singleCountry)->id);
        var oldAreaId = @json(old('area_id'));
        var minimumOrder = {{ get_setting('minimum_order_amount_check') == 1 ? (float) get_setting('minimum_order_amount') : 0 }};
        var T = {
            fill: @json(translate('Please fill in the highlighted fields.')),
            phone: @json(translate('Enter a valid mobile number, e.g. 01712345678.')),
            trx: @json(translate('Please enter the Transaction ID (TrxID) of your payment.')),
            address: @json(translate('Please choose a delivery address.')),
            payment: @json(translate('Please choose a payment method.')),
            minimum: @json(translate('Your order amount is less than the minimum order amount')),
            noArea: @json(translate('Select thana / area'))
        };

        function bdPhone(value) {
            var map = {'০':'0','১':'1','২':'2','৩':'3','৪':'4','৫':'5','৬':'6','৭':'7','৮':'8','৯':'9'};
            var digits = String(value || '').replace(/[০-৯]/g, function (d) { return map[d]; }).replace(/\D+/g, '');
            if (digits.indexOf('880') === 0) digits = digits.substring(2);
            else if (/^1[3-9]\d{8}$/.test(digits)) digits = '0' + digits;
            return /^01[3-9]\d{8}$/.test(digits) ? digits : null;
        }

        function addressMode() { return $('#address_mode').val(); }

        function countryId() {
            return singleCountryId || $('#mc-country').val() || 0;
        }

        function refreshTotals() {
            var total = $.trim($('#cart_summary .cart-total td').last().text());
            $('.mc-total-text').text(total);
        }

        // Delivery charge for the chosen address / district.
        var deliverySeq = 0;
        window.mcRefreshDelivery = function () {
            var data = { _token: AIZ.data.csrf, address_mode: addressMode() };
            if (addressMode() === 'saved') {
                data.address_id = $('#address_id').val();
                if (!data.address_id) return;
            } else {
                data.address_id = countryId();
                data.city_id = $('#mc-city').val() || 0;
                data.area_id = $('#mc-area').val() || 0;
            }
            var seq = ++deliverySeq;
            $('.aiz-refresh').addClass('active');
            $.post('{{ route('checkout.updateDeliveryAddress') }}', data, function (res) {
                if (seq !== deliverySeq) return; // a newer choice is on its way
                $('#cart_summary').html(res.cart_summary);
                if ($('#delivery_info').length) {
                    $('#delivery_info').find('> :not(h2)').remove();
                    $('#delivery_info').append(res.delivery_info);
                    AIZ.plugins.bootstrapSelect('refresh');
                }
                var hasLocation = addressMode() === 'saved' || data.city_id;
                $('#mc-delivery-amount').text(res.shipping_total);
                $('#mc-delivery-zone').text(res.zone_label ? '(' + res.zone_label + ')' : '');
                $('#mc-delivery-line').toggleClass('d-none', !hasLocation);
                refreshTotals();
            }).always(function () {
                $('.aiz-refresh').removeClass('active');
            });
        };

        function loadAreas(cityId, selected) {
            var $area = $('#mc-area');
            $area.html('');
            if (!cityId) {
                $('#mc-area-group').addClass('d-none'); $('#mc-city-group').removeClass('col-md-6').addClass('col-md-12');
                AIZ.plugins.bootstrapSelect('refresh');
                return $.Deferred().resolve().promise();
            }
            return $.post('{{ route('get-area') }}', { _token: AIZ.data.csrf, city_id: cityId }, function (res) {
                var $options = $('<select></select>').html(JSON.parse(res)).find('option').filter(function () { return this.value !== ''; });
                if ($options.length) {
                    $area.html($options);
                    $area.val(selected || '');
                    $('#mc-area-group').removeClass('d-none'); $('#mc-city-group').removeClass('col-md-12').addClass('col-md-6');
                } else {
                    $('#mc-area-group').addClass('d-none'); $('#mc-city-group').removeClass('col-md-6').addClass('col-md-12');
                }
                AIZ.plugins.bootstrapSelect('refresh');
            });
        }

        function loadDistricts(countryIdValue) {
            return $.post('{{ route('get-city-by-country') }}', { _token: AIZ.data.csrf, country_id: countryIdValue }, function (res) {
                var $options = $('<select></select>').html(JSON.parse(res)).find('option').filter(function () { return this.value !== ''; });
                $('#mc-city').html($options).val('');
                AIZ.plugins.bootstrapSelect('refresh');
            });
        }

        // Address choice (signed-in customers with saved addresses).
        $(document).on('change', 'input[name="address_choice"]', function () {
            var mode = $(this).data('mode');
            $('#address_mode').val(mode);
            $('#address_id').val(mode === 'saved' ? this.value : '');
            $('#new-address-fields').toggleClass('d-none', mode !== 'new');
            mcRefreshDelivery();
        });

        $('#mc-country').on('change', function () {
            loadDistricts(this.value).always(function () { loadAreas(null); mcRefreshDelivery(); });
        });
        $('#mc-city').on('change', function () {
            loadAreas(this.value);
            mcRefreshDelivery();
        });
        $('#mc-area').on('change', mcRefreshDelivery);

        // Payment choice.
        function paymentChanged() {
            var $checked = $('input[name="payment_option"]:checked');
            var wallet = $checked.data('wallet');
            var offline = $checked.data('offline');
            $('.mc-wallet-help').addClass('d-none');
            $('.mc-offline-help').html('');
            $('.mc-sender-group').toggleClass('d-none', !wallet);
            if (wallet) {
                $('.mc-wallet-help[data-for="' + wallet + '"]').removeClass('d-none');
            } else if (offline) {
                $('.mc-offline-help').html($('#offline_info_' + offline).html());
            }
            $('#mc-trx-box').toggleClass('d-none', !(wallet || offline));
        }
        $(document).on('change', 'input[name="payment_option"]', paymentChanged);

        // Pickup point / carrier choice (only rendered when they exist).
        window.show_pickup_point = function (el, user_id) {
            var type = $(el).val(), target = $(el).data('target'), type_id = null;
            if (type === 'home_delivery' || type === 'carrier') {
                $(target).addClass('d-none');
                $('.carrier_id_' + user_id).removeClass('d-none');
            } else {
                $(target).removeClass('d-none');
                $('.carrier_id_' + user_id).addClass('d-none');
            }
            if (type === 'carrier') type_id = $('input[name=carrier_id_' + user_id + ']:checked').val();
            else if (type === 'pickup_point') type_id = $('select[name=pickup_point_id_' + user_id + ']').val();
            updateDeliveryInfo(type, type_id, user_id);
        };
        window.updateDeliveryInfo = function (shipping_type, type_id, user_id) {
            $('.aiz-refresh').addClass('active');
            $.post('{{ route('checkout.updateDeliveryInfo') }}', {
                _token: AIZ.data.csrf, shipping_type: shipping_type, type_id: type_id, user_id: user_id,
                address_mode: addressMode(), country_id: countryId(),
                city_id: $('#mc-city').val() || 0, area_id: $('#mc-area').val() || 0
            }, function (html) {
                $('#cart_summary').html(html);
                refreshTotals();
            }).always(function () { $('.aiz-refresh').removeClass('active'); });
        };

        // ------------------------------------------------------------------
        // Submit
        // ------------------------------------------------------------------
        function loading(el, on) {
            $(el).prop('disabled', on);
            $(el).find('.btn-text').toggleClass('d-none', on);
            $(el).find('.btn-loader').toggleClass('d-none', !on);
        }

        function validate() {
            var firstBad = null;
            $('.is-invalid').removeClass('is-invalid');
            function bad(el) { $(el).addClass('is-invalid').closest('.bootstrap-select').find('.dropdown-toggle').addClass('is-invalid'); firstBad = firstBad || el; }

            if (addressMode() === 'saved') {
                if (!$('#address_id').val()) { AIZ.plugins.notify('danger', T.address); return false; }
            } else {
                $('#new-address-fields [data-mc-required]').each(function () {
                    if (!$.trim($(this).val() || '')) bad(this);
                });
                if (!$('#mc-area-group').hasClass('d-none') && !$('#mc-area').val()) bad($('#mc-area')[0]);
                var $phone = $('#mc-phone');
                if ($.trim($phone.val()) && !bdPhone($phone.val())) { bad($phone[0]); AIZ.plugins.notify('danger', T.phone); }
            }
            var $checked = $('input[name="payment_option"]:checked');
            if (!$checked.length) {
                AIZ.plugins.notify('danger', T.payment);
                var $box = $('#mc-cod-blocked');
                ($box.length ? $box : $('input[name="payment_option"]').first()).closest('.card')[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
                return false;
            }
            if (($checked.data('wallet') || $checked.data('offline')) && !$.trim($('#trx_id').val())) {
                bad($('#trx_id')[0]);
                AIZ.plugins.notify('danger', T.trx);
            }
            if (firstBad) {
                if (!$(firstBad).is('#trx_id, #mc-phone')) AIZ.plugins.notify('danger', T.fill);
                var target = $(firstBad).closest('.form-group')[0] || firstBad;
                target.scrollIntoView({ behavior: 'smooth', block: 'center' });
                return false;
            }
            if (minimumOrder && parseFloat($('#sub_total').val()) < minimumOrder) {
                AIZ.plugins.notify('danger', T.minimum);
                return false;
            }
            return true;
        }

        function checkoutPhone() {
            return addressMode() === 'saved' ? null : bdPhone($('#mc-phone').val());
        }

        window.mcSubmit = function (el) {
            if (!validate()) return;
            $('#wallet_payment_input').remove();
            var cod = $('input[name="payment_option"]:checked').val() === 'cash_on_delivery';
            var phone = checkoutPhone();
            if (codOtp && cod && !(phone && phone === verifiedPhone)) {
                sendOtp(el);
                return;
            }
            loading(el, true);
            $('#checkout-form').submit();
        };

        window.mcPayWithWallet = function (el) {
            if (!validate()) return;
            $('input[name="payment_option"]').prop('checked', false);
            $('#checkout-form').append('<input type="hidden" name="payment_option" value="wallet" id="wallet_payment_input">');
            loading($('#submitOrderBtn'), true);
            $('#checkout-form').submit();
        };

        // Cash on delivery: SMS code
        function sendOtp(el) {
            loading(el, true);
            $.post('{{ route('checkout.cod_otp.send') }}', {
                _token: AIZ.data.csrf,
                phone: $('#mc-phone').val(),
                address_id: addressMode() === 'saved' ? $('#address_id').val() : ''
            }, function (res) {
                loading(el, false);
                if (!res.status) { AIZ.plugins.notify('danger', res.message); return; }
                if (res.verified) { loading(el, true); $('#checkout-form').submit(); return; }
                $('#mc-otp-message').text(res.message);
                $('#mc-otp-code').val('');
                $('#mc-otp-modal').modal('show');
                setTimeout(function () { $('#mc-otp-code').focus(); }, 400);
            }).fail(function () {
                loading(el, false);
                AIZ.plugins.notify('danger', @json(translate('Something went wrong. Please try again.')));
            });
        }

        $('#mc-otp-resend').on('click', function () { sendOtp($('#submitOrderBtn')); });

        $('#mc-otp-form').on('submit', function (e) {
            e.preventDefault();
            $.post('{{ route('checkout.cod_otp.verify') }}', { _token: AIZ.data.csrf, otp_code: $('#mc-otp-code').val() }, function (res) {
                if (!res.status) { AIZ.plugins.notify('danger', res.message); return; }
                verifiedPhone = checkoutPhone();
                $('#mc-otp-modal').modal('hide');
                loading($('#submitOrderBtn'), true);
                $('#checkout-form').submit();
            });
        });

        // Coupon (the form lives in the order summary).
        $(document).on('click', '#coupon-apply', function () {
            @if (Auth::check() && Auth::user()->user_type == 'customer')
                $.ajax({
                    headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content') },
                    method: 'POST', url: '{{ route('checkout.apply_coupon_code') }}',
                    data: new FormData($('#apply-coupon-form')[0]), cache: false, contentType: false, processData: false,
                    success: function (data) {
                        AIZ.plugins.notify(data.response_message.response, data.response_message.message);
                        $('#cart_summary').html(data.html);
                        refreshTotals();
                    }
                });
            @elseif (Auth::check())
                AIZ.plugins.notify('warning', @json(translate('Please Login as a customer to apply coupon code.')));
            @else
                $('#login_modal').modal('show');
            @endif
        });
        $(document).on('click', '#coupon-remove', function () {
            $.ajax({
                headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content') },
                method: 'POST', url: '{{ route('checkout.remove_coupon_code') }}',
                data: new FormData($('#remove-coupon-form')[0]), cache: false, contentType: false, processData: false,
                success: function (data) { $('#cart_summary').html(data); refreshTotals(); }
            });
        });

        $(document).ready(function () {
            paymentChanged();
            refreshTotals();
            if (addressMode() === 'new') {
                var city = $('#mc-city').val();
                if (city) {
                    loadAreas(city, oldAreaId).always(mcRefreshDelivery);
                }
            }
            @if ($errors->has('otp_code') && $codOtp)
                sendOtp($('#submitOrderBtn'));
            @endif
        });
    })();
</script>

@if (get_setting('google_analytics') == 1)
    <script>
        window.dataLayer = window.dataLayer || [];
        dataLayer.push({
            'event': 'begin_checkout',
            'ecommerce': { 'currency': '{{ get_system_currency()->code }}', 'value': {{ (float) $total }} }
        });
    </script>
@endif
@endsection
