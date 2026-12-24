{{--
    Pay by card on Pay for {Pro} (behind the card_payments flag), above the bank details: the person goes to Freemius's
    secure page with their account's email locked, after reading what happens there. The form posts to the console,
    which notes the start and sends them on (CardCheckoutController).
--}}
        <section class="el-set-section" data-card-pay>
            <div class="el-set-box" style="padding:16px">
                <form method="POST" action="{{ $card['url'] }}">
                    @csrf
                    <button type="submit" class="el-btn el-btn-outline el-btn-block">@svg('heroicon-o-credit-card', ['aria-hidden' => 'true', 'style' => 'width:20px;height:20px;flex:none']) {{ __('Pay by card') }}</button>
                </form>
                <p class="el-set-sub" style="margin-top:8px">{{ __("This opens Freemius, our card payment partner, where you see the price in US dollars before you pay. You pay as :email. We never see your card number.", ['email' => $card['email']]) }}</p>
            </div>
            <p class="el-set-sub" style="margin-top:16px;padding-inline:16px">{{ __('Or pay by bank transfer') }}</p>
        </section>

