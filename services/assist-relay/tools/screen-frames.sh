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

cat > "$WORK/tree-site.txt" <<'TXT'
BRIGHTCART-SITE
  about.php
  contact.php
  index.php
v includes
    footer.php
    header.php
v assets
    site.css
TXT

cat > "$WORK/contact.txt" <<'TXT'
<?php
require __DIR__ . '/includes/header.php';

$sent = false;
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['name'] ?? '');
    $email = filter_var($_POST['email'] ?? '', FILTER_VALIDATE_EMAIL);
    $message = trim($_POST['message'] ?? '');

    if ($name === '' || !$email || $message === '') {
        $error = 'Please fill in every field.';
    } else {
        mail('hello@brightcart.example', "Contact from $name", $message, "Reply-To: $email");
        $sent = true;
    }
}
?>
<form method="post">
  <input name="name" placeholder="Your name">
  <input name="email" type="email" placeholder="Email">
  <textarea name="message"></textarea>
  <button>Send</button>
</form>
<?php require __DIR__ . '/includes/footer.php'; ?>
TXT

cat > "$WORK/tree-reports.txt" <<'TXT'
ANALYTICS
v sql
    customers.sql
    reports.sql
  README.md
TXT

cat > "$WORK/reports.txt" <<'TXT'
-- Monthly revenue by product category
SELECT
    c.name AS category,
    strftime('%Y-%m', o.created_at) AS month,
    COUNT(DISTINCT o.id) AS orders,
    SUM(oi.quantity * oi.unit_price) AS revenue
FROM orders o
JOIN order_items oi ON oi.order_id = o.id
JOIN products p ON p.id = oi.product_id
JOIN categories c ON c.id = p.category_id
WHERE o.status = 'paid'
  AND o.created_at >= date('now', '-12 months')
GROUP BY c.name, month
ORDER BY month DESC, revenue DESC;
TXT

cat > "$WORK/tree-sync.txt" <<'TXT'
ORDER-SYNC
  sync_orders.py
  requirements.txt
  orders.csv
TXT

cat > "$WORK/sync.txt" <<'TXT'
import csv
import os

import requests

API_URL = "https://api.brightcart.example/v1/orders"
TOKEN = os.environ["BRIGHTCART_TOKEN"]


def read_orders(path):
    with open(path, newline="") as f:
        return list(csv.DictReader(f))


def push(order):
    response = requests.post(
        API_URL,
        json={"ref": order["ref"], "total": float(order["total"])},
        headers={"Authorization": f"Bearer {TOKEN}"},
        timeout=10,
    )
    response.raise_for_status()


if __name__ == "__main__":
    for order in read_orders("orders.csv"):
        push(order)
        print("sent", order["ref"])
TXT

cat > "$WORK/order-service.txt" <<'TXT'
<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;

class OrderService
{
    public function create(array $items, int $customerId): Order
    {
        return DB::transaction(function () use ($items, $customerId) {
            $order = Order::create(['customer_id' => $customerId, 'status' => 'new']);
            foreach ($items as $item) {
                $order->items()->create($item);
            }
            $order->update(['total' => $order->items->sum('line_total')]);
            return $order;
        });
    }

    public function cancel(Order $order): void
    {
        abort_if($order->status === 'shipped', 422, 'Already shipped.');
        $order->update(['status' => 'cancelled']);
    }

TXT

cat > "$WORK/tree-salon.txt" <<'TXT'
SALON-API
v app
  v Models
      Booking.php
      Customer.php
v database
  v migrations
      2026_11_02_create_bookings_table.php
      2026_11_01_create_customers_table.php
> routes
TXT

cat > "$WORK/bookings.txt" <<'TXT'
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('service');
            $table->dateTime('starts_at');
            $table->unsignedSmallInteger('minutes')->default(30);
            $table->string('status')->default('booked');
            $table->timestamps();
            $table->unique(['starts_at', 'service']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bookings');
    }
};
TXT

editor "$OUT/05-contact-page.png" "contact.php - brightcart-site - Visual Studio Code" \
  "contact.php" "$WORK/tree-site.txt" "$WORK/contact.txt"
editor "$OUT/07-reports-sql.png" "reports.sql - analytics - Visual Studio Code" \
  "sql/reports.sql" "$WORK/tree-reports.txt" "$WORK/reports.txt"
editor "$OUT/08-sync-orders.png" "sync_orders.py - order-sync - Visual Studio Code" \
  "sync_orders.py" "$WORK/tree-sync.txt" "$WORK/sync.txt"
editor "$OUT/10-order-service.png" "OrderService.php - shop-admin - Visual Studio Code" \
  "app/Services/OrderService.php   (lines 1-27 of 96)" "$WORK/tree-shop.txt" "$WORK/order-service.txt"
editor "$OUT/11-bookings-migration.png" "2026_11_02_create_bookings_table.php - salon-api - Visual Studio Code" \
  "database/migrations/2026_11_02_create_bookings_table.php" "$WORK/tree-salon.txt" "$WORK/bookings.txt"

# A repo's home page in a browser: the file list and the README.
magick -size 1100x660 xc:'#ffffff' \
  -fill '#e3e6ea' -draw 'rectangle 0,0 1100,40' \
  -font "$FONT" -pointsize 14 -fill '#333333' -annotate +20+26 "https://git.example.com/brightcart/shop-admin" \
  -pointsize 20 -fill '#111111' -annotate +40+80 "brightcart / shop-admin" \
  -fill '#f6f8fa' -stroke '#d0d7de' -draw 'rectangle 40,100 1060,400' -stroke none \
  -pointsize 14 -fill '#24292f' \
  -annotate +60+130 "app/" -annotate +60+158 "bootstrap/" -annotate +60+186 "config/" -annotate +60+214 "database/" \
  -annotate +60+242 "public/" -annotate +60+270 "resources/" -annotate +60+298 "routes/" -annotate +60+326 "tests/" \
  -annotate +60+354 "composer.json" -annotate +60+382 "README.md" \
  -fill '#57606a' -annotate +700+130 "3 days ago" -annotate +700+298 "last week" -annotate +700+382 "2 weeks ago" \
  -fill '#111111' -pointsize 18 -annotate +40+440 "README.md" \
  -pointsize 14 -fill '#24292f' \
  -annotate +40+475 "Shop admin for BrightCart, built with Laravel." \
  -annotate +40+500 "Pages and their URLs: routes/web.php" \
  -annotate +40+525 "Admin screens: app/Http/Controllers" \
  -annotate +40+550 "Run: composer install, then php artisan serve" \
  -depth 8 "$WORK/repo.png"
magick "$WORK/repo.png" -strip "$OUT/09-repo-home.png"

# Fewer colours, no dithering: the text stays sharp and each picture is about a third of the size.
for png in "$OUT"/*.png; do
  magick "$png" +dither -colors 64 -strip "PNG8:$png"
done

ls -l "$OUT"
