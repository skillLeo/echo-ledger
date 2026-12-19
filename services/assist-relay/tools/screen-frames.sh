#!/bin/sh
# Builds the screen-help eval's frames (eval/screen/frames): small synthetic pictures of a code editor, and of a meeting
# window showing the other side's shared screen, as the desktop app sends them. Every name and line in them is made up
# for the eval. Needs ImageMagick 7 (`magick`) and a monospaced font file; FONT overrides the default.
#
#   tools/screen-frames.sh
#
# The output is committed; run this again only to change a frame, and update the cases' `visible_files` with it.
set -eu

FONT="${FONT:-/System/Library/Fonts/SFNSMono.ttf}"
[ -f "$FONT" ] || FONT=/usr/share/fonts/truetype/dejavu/DejaVuSansMono.ttf
OUT="$(cd "$(dirname "$0")/.." && pwd)/eval/screen/frames"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
mkdir -p "$OUT"

# editor <out> <window title> <tab> <tree file> <code file> [x offset y offset: the window inside a meeting frame]
editor() {
  magick -size 1100x660 xc:'#1f2329' \
    -fill '#2b3038' -draw 'rectangle 0,0 1100,28' \
    -font "$FONT" -pointsize 13 -fill '#c9d1d9' -annotate +12+19 "$2" \
    -fill '#252a31' -draw 'rectangle 0,28 250,660' \
    -fill '#aab3bd' -annotate +12+52 "@$4" \
    -fill '#2f353d' -draw 'rectangle 250,28 1100,56' \
    -fill '#e6edf3' -annotate +266+47 "$3" \
    -fill '#d4d4d4' -annotate +266+82 "@$5" \
    -depth 8 -strip "$1"
}

# meeting <out> <meeting title> <inner picture> <name of who shares>
meeting() {
  magick -size 1200x760 xc:'#111316' \
    -font "$FONT" -pointsize 13 -fill '#e6e6e6' -annotate +14+22 "$2" \
    -fill '#22c55e' -draw 'rectangle 940,8 1186,32' -fill '#0b2e17' -annotate +952+25 "$4 is sharing" \
    \( "$3" -resize 1160x700 \) -geometry +20+44 -composite \
    -depth 8 -strip "$1"
}

cat > "$WORK/tree-shop.txt" <<'TXT'
SHOP-ADMIN
v app
  v Http
    v Controllers
      v Auth
          LoginController.php
        DashboardController.php
        UserController.php
  v Models
      Order.php
      User.php
> database
> resources
v routes
    api.php
    web.php
  composer.json
TXT

cat > "$WORK/dashboard.txt" <<'TXT'
<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless($user->isAdmin(), 403);

        $orders = Order::with('customer')
            ->where('created_at', '>=', now()->subDays(30))
            ->latest()
            ->paginate(20);

        return view('dashboard.index', [
            'orders' => $orders,
            'total' => $orders->total(),
        ]);
    }
}
TXT

cat > "$WORK/login.txt" <<'TXT'
<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LoginController extends Controller
{
    public function store(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            return back()->withErrors(['email' => 'These details do not match.']);
        }

        $request->session()->regenerate();

        return redirect()->intended('/dashboard');
    }
}
TXT

cat > "$WORK/user.txt" <<'TXT'
<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class UserController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:users'],
            'password' => ['required', 'min:8'],
        ]);

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
        ]);

        return redirect()->route('users.show', $user);
    }
}
TXT

cat > "$WORK/tree-web.txt" <<'TXT'
CHECKOUT-WEB
v src
  v components
      CartSummary.tsx
      CheckoutButton.tsx
  v lib
      payments.ts
    App.tsx
  package.json
TXT

cat > "$WORK/checkout.txt" <<'TXT'
import { useState } from "react";
import { startCheckout } from "../lib/payments";

type Props = { cartId: string };

export function CheckoutButton({ cartId }: Props) {
  const [loading, setLoading] = useState(false);

  async function onClick() {
    setLoading(true);
    try {
      await startCheckout(cartId);
    } finally {
      setLoading(false);
    }
  }

  return (
    <button className="btn-primary" onClick={onClick}>
      Pay now
    </button>
  );
}
TXT

editor "$OUT/01-dashboard-controller.png" "DashboardController.php - shop-admin - Visual Studio Code" \
  "app/Http/Controllers/DashboardController.php" "$WORK/tree-shop.txt" "$WORK/dashboard.txt"
editor "$OUT/03-login-controller.png" "LoginController.php - shop-admin - Visual Studio Code" \
  "app/Http/Controllers/Auth/LoginController.php" "$WORK/tree-shop.txt" "$WORK/login.txt"
editor "$OUT/04-user-controller.png" "UserController.php - shop-admin - Visual Studio Code" \
  "app/Http/Controllers/UserController.php" "$WORK/tree-shop.txt" "$WORK/user.txt"

# The other side's shared screen inside a meeting window: a pricing page in a browser.
magick -size 1100x660 xc:'#f6f7f9' \
  -fill '#e3e6ea' -draw 'rectangle 0,0 1100,40' \
  -font "$FONT" -pointsize 14 -fill '#333333' -annotate +20+26 "https://staging.brightcart.example/pricing" \
  -pointsize 28 -fill '#111111' -annotate +380+110 "Simple pricing" \
  -pointsize 14 -fill '#555555' -annotate +330+140 "Billed monthly. Cancel anytime. Prices in USD." \
  -fill '#ffffff' -stroke '#d0d4da' -draw 'rectangle 120,180 420,560' -draw 'rectangle 680,180 980,560' -stroke none \
  -pointsize 20 -fill '#111111' -annotate +150+220 "Starter" -annotate +710+220 "Growth" \
  -pointsize 30 -annotate +150+270 "\$9 / month" -annotate +710+270 "\$29 / month" \
  -pointsize 14 -fill '#444444' \
  -annotate +150+320 "1 store" -annotate +150+345 "100 orders a month" -annotate +150+370 "Email support" \
  -annotate +710+320 "3 stores" -annotate +710+345 "Unlimited orders" -annotate +710+370 "Priority support" \
  -fill '#2563eb' -draw 'rectangle 150,480 390,525' -draw 'rectangle 710,480 950,525' \
  -fill '#ffffff' -pointsize 16 -annotate +215+509 "Choose Starter" -annotate +770+509 "Choose Growth" \
  -fill '#777777' -pointsize 12 -annotate +420+620 "Secure payment with Stripe Checkout" \
  -depth 8 "$WORK/pricing.png"
meeting "$OUT/02-shared-pricing-page.png" "Zoom Meeting" "$WORK/pricing.png" "Sara Malik"

# The other side's editor, shared in a meeting, as a JPEG.
editor "$WORK/checkout.png" "CheckoutButton.tsx - checkout-web - Visual Studio Code" \
  "src/components/CheckoutButton.tsx" "$WORK/tree-web.txt" "$WORK/checkout.txt"
meeting "$WORK/06-shared.png" "Google Meet - Weekly sync" "$WORK/checkout.png" "Ali Raza"
magick "$WORK/06-shared.png" -quality 82 -strip "$OUT/06-shared-checkout-button.jpg"

ls -l "$OUT"
