//! Connect project folder (plan V23-29): changes from the relay, as a person applies them to their own project. Five
//! scripted changes on a sample Laravel project and five on a sample Next.js project are shown as a diff, applied as
//! shown and undone, leaving each project byte for byte as it was; nothing is ever written outside the folder, through
//! `..` or a link; a file saved after its diff was shown is never written over; a look takes 8 files and 48 KB at most,
//! and never a `.env` file, a key or a certificate; a change answer's honest time line reaches the card as the relay
//! wrote it.

use std::collections::BTreeMap;
use std::fs;
use std::path::{Path, PathBuf};

use desktop_lib::assist::card::relay_message;
use desktop_lib::assist::project::{BYTES_PER_LOOK, FILES_PER_QUESTION, Folder, UNDO_ROOT};
use desktop_lib::assist::protocol::{ClientMessage, Edit, ScreenProject, ServerMessage, parse};
use desktop_lib::assist::screen_help::{project_for, request};

/// A secret's text: found in no message, ever.
const SECRET: &str = "never-leaves-this-computer-7f3a";

/// A sample private key file: its head and tail put together here, so the repository never holds a key block.
fn key_file() -> String {
    let (dashes, what) = ("-----", ["PRIVATE", "KEY"].join(" "));
    format!("{dashes}BEGIN {what}{dashes}\n{SECRET}\n{dashes}END {what}{dashes}\n")
}

fn write(root: &Path, files: &[(&str, &str)]) {
    for (path, text) in files {
        let full = root.join(path);
        fs::create_dir_all(full.parent().unwrap()).unwrap();
        fs::write(full, text).unwrap();
    }
}

/// A small Laravel project: its controllers, routes, a model, a migration, a view and a config file; with a `.env`, a
/// key, `vendor/` and `node_modules/` as a real one has them.
fn laravel(parent: &Path) -> PathBuf {
    let root = parent.join("shop-admin");
    write(
        &root,
        &[
            ("composer.json", "{\n    \"name\": \"acme/shop-admin\",\n    \"require\": {\n        \"laravel/framework\": \"^11.0\"\n    }\n}\n"),
            ("artisan", "#!/usr/bin/env php\n<?php\n"),
            (
                "app/Http/Controllers/UserController.php",
                "<?php\n\nnamespace App\\Http\\Controllers;\n\nuse App\\Models\\User;\nuse Illuminate\\Http\\Request;\n\nclass UserController extends Controller\n{\n    public function index()\n    {\n        return User::paginate(20);\n    }\n\n    public function store(Request $request)\n    {\n        $data = $request->validate([\n            'name' => ['required', 'string', 'max:255'],\n            'email' => ['required', 'email', 'unique:users'],\n        ]);\n\n        return User::create($data);\n    }\n}\n",
            ),
            ("app/Models/User.php", "<?php\n\nnamespace App\\Models;\n\nclass User extends Model\n{\n    protected $fillable = ['name', 'email'];\n}\n"),
            ("routes/web.php", "<?php\n\nuse App\\Http\\Controllers\\UserController;\n\nRoute::get('/users', [UserController::class, 'index']);\nRoute::post('/users', [UserController::class, 'store']);\n"),
            (
                "database/migrations/2026_01_01_000000_create_users_table.php",
                "<?php\n\nreturn new class extends Migration\n{\n    public function up(): void\n    {\n        Schema::create('users', function (Blueprint $table) {\n            $table->id();\n            $table->string('name');\n            $table->string('email')->unique();\n            $table->timestamps();\n        });\n    }\n};\n",
            ),
            ("resources/views/users/index.blade.php", "@extends('layouts.app')\n\n@section('content')\n    <h1>Users</h1>\n@endsection\n"),
            ("config/app.php", "<?php\r\n\r\nreturn [\r\n    'name' => env('APP_NAME', 'Shop'),\r\n    'timezone' => 'UTC',\r\n];\r\n"),
            (".env", &format!("APP_KEY=base64:{SECRET}\nDB_PASSWORD={SECRET}\n")),
            (".env.example", "APP_KEY=\nDB_PASSWORD=\n"),
            ("storage/oauth-private.key", &key_file()),
            ("vendor/laravel/framework/src/Foundation/Application.php", "<?php // vendor\n"),
            ("node_modules/axios/index.js", "module.exports = {};\n"),
        ],
    );
    root
}

/// A small Next.js project: its pages, a component, a helper and its config; with `.env.local`, a certificate,
/// `node_modules/` and `.next/`.
fn next(parent: &Path) -> PathBuf {
    let root = parent.join("storefront");
    write(
        &root,
        &[
            ("package.json", "{\n  \"name\": \"storefront\",\n  \"scripts\": {\n    \"dev\": \"next dev\"\n  }\n}\n"),
            ("next.config.js", "/** @type {import('next').NextConfig} */\nconst nextConfig = {\n  reactStrictMode: true,\n};\n\nmodule.exports = nextConfig;\n"),
            (
                "app/page.tsx",
                "import { ProductList } from \"../components/ProductList\";\n\nexport default function Home() {\n  return (\n    <main>\n      <h1>Products</h1>\n      <ProductList />\n    </main>\n  );\n}\n",
            ),
            ("app/layout.tsx", "export default function RootLayout({ children }: { children: React.ReactNode }) {\n  return (\n    <html lang=\"en\">\n      <body>{children}</body>\n    </html>\n  );\n}\n"),
            (
                "components/ProductList.tsx",
                "import { getProducts } from \"../lib/api\";\n\nexport async function ProductList() {\n  const products = await getProducts();\n  return (\n    <ul>\n      {products.map((p) => (\n        <li key={p.id}>{p.name}</li>\n      ))}\n    </ul>\n  );\n}\n",
            ),
            ("lib/api.ts", "export async function getProducts() {\n  const res = await fetch(\"/api/products\");\n  return res.json();\n}\n"),
            (".env.local", &format!("STRIPE_SECRET_KEY=sk_live_{SECRET}\n")),
            ("certs/localhost.pem", &format!("-----BEGIN CERTIFICATE-----\n{SECRET}\n-----END CERTIFICATE-----\n")),
            ("node_modules/next/dist/server.js", "module.exports = {};\n"),
            (".next/cache/build.json", "{}\n"),
        ],
    );
    root
}

/// Every file under `dir` with its bytes, but the undo copies' folder (`.echoledger`, which git ignores).
fn files_under(dir: &Path) -> BTreeMap<PathBuf, Vec<u8>> {
    let mut out = BTreeMap::new();
    let mut stack = vec![dir.to_path_buf()];
    while let Some(at) = stack.pop() {
        for entry in fs::read_dir(&at).unwrap().flatten() {
            let path = entry.path();
            let kind = entry.file_type().unwrap();
            if kind.is_dir() {
                if entry.file_name() != UNDO_ROOT {
                    stack.push(path);
                }
            } else {
                out.insert(path.strip_prefix(dir).unwrap().to_path_buf(), fs::read(&path).unwrap_or_default());
            }
        }
    }
    out
}

fn edit(path: &str, find: &str, replace: &str) -> Edit {
    Edit { path: path.into(), find: find.into(), replace: replace.into() }
}

/// One scripted change: shown, applied as shown, every file as the edits say, then undone.
fn apply_and_undo(root: &Path, name: &str, edits: &[Edit], expect: &[(&str, &str)]) {
    let folder = Folder::index(root).unwrap();
    let before = files_under(root);
    let shown = folder.preview(edits).unwrap_or_else(|why| panic!("{name}: {why}"));
    assert!(!shown.files.is_empty(), "{name}: the diff shows each file");
    assert_eq!(files_under(root), before, "{name}: showing the change writes nothing");
    let applied = folder.apply_shown(edits, &format!("sh-{}", name.replace(' ', "-")), &shown.hash).unwrap_or_else(|why| panic!("{name}: {why}"));
    for (path, text) in expect {
        let written = fs::read_to_string(root.join(path)).unwrap();
        assert!(written.contains(text), "{name}: {path} has {text:?}");
    }
    // The undo copy of each file it replaced, inside the folder.
    let undo = root.join(UNDO_ROOT).join("undo").join(&applied.snapshot);
    for file in applied.files.iter().filter(|f| f.before.is_some()) {
        assert_eq!(fs::read_to_string(undo.join(&file.path)).unwrap(), file.before.clone().unwrap(), "{name}: its undo copy");
    }
    folder.undo(&applied).unwrap_or_else(|why| panic!("{name}: undo: {why}"));
    assert_eq!(files_under(root), before, "{name}: undone, the project is as it was");
    assert!(!undo.exists(), "{name}: the undo copy goes with the Undo");
}

#[test]
fn five_changes_to_a_laravel_project_apply_and_undo_cleanly() {
    let dir = tempfile::tempdir().unwrap();
    let root = laravel(dir.path());
    let controller = "app/Http/Controllers/UserController.php";
    // 1. A rule added to the validation.
    apply_and_undo(
        &root,
        "phone rule",
        &[edit(controller, "            'email' => ['required', 'email', 'unique:users'],\n", "            'email' => ['required', 'email', 'unique:users'],\n            'phone' => ['nullable', 'string', 'max:20'],\n")],
        &[(controller, "'phone' => ['nullable'")],
    );
    // 2. Two edits in one file: the model takes the phone too, and hides it.
    apply_and_undo(
        &root,
        "model fields",
        &[
            edit("app/Models/User.php", "protected $fillable = ['name', 'email'];", "protected $fillable = ['name', 'email', 'phone'];"),
            edit("app/Models/User.php", "class User extends Model\n{\n", "class User extends Model\n{\n    protected $hidden = ['phone'];\n\n"),
        ],
        &[("app/Models/User.php", "'phone'];\n\n    protected $fillable")],
    );
    // 3. A new migration (a new file) and the route to a new action, across files.
    apply_and_undo(
        &root,
        "migration and route",
        &[
            edit("database/migrations/2026_02_01_000000_add_phone_to_users.php", "", "<?php\n\nreturn new class extends Migration\n{\n    public function up(): void\n    {\n        Schema::table('users', fn (Blueprint $table) => $table->string('phone')->nullable());\n    }\n};\n"),
            edit("routes/web.php", "Route::post('/users', [UserController::class, 'store']);\n", "Route::post('/users', [UserController::class, 'store']);\nRoute::delete('/users/{user}', [UserController::class, 'destroy']);\n"),
        ],
        &[("database/migrations/2026_02_01_000000_add_phone_to_users.php", "string('phone')"), ("routes/web.php", "'destroy'")],
    );
    // 4. A new folder of files: a request class and its use in the controller.
    apply_and_undo(
        &root,
        "form request",
        &[
            edit("app/Http/Requests/StoreUserRequest.php", "", "<?php\n\nnamespace App\\Http\\Requests;\n\nclass StoreUserRequest extends FormRequest\n{\n}\n"),
            edit(controller, "public function store(Request $request)", "public function store(StoreUserRequest $request)"),
        ],
        &[("app/Http/Requests/StoreUserRequest.php", "class StoreUserRequest"), (controller, "StoreUserRequest $request")],
    );
    // 5. A file with Windows line endings, edited with plain newlines.
    apply_and_undo(
        &root,
        "config with crlf",
        &[edit("config/app.php", "    'timezone' => 'UTC',\n", "    'timezone' => 'Asia/Karachi',\n    'locale' => 'en',\n")],
        &[("config/app.php", "'timezone' => 'Asia/Karachi',\r\n    'locale' => 'en',\r\n")],
    );
}

#[test]
fn five_changes_to_a_next_js_project_apply_and_undo_cleanly() {
    let dir = tempfile::tempdir().unwrap();
    let root = next(dir.path());
    // 1. The page's heading.
    apply_and_undo(&root, "heading", &[edit("app/page.tsx", "<h1>Products</h1>", "<h1>Our products</h1>")], &[("app/page.tsx", "Our products")]);
    // 2. A new component, used on the page.
    apply_and_undo(
        &root,
        "search box",
        &[
            edit("components/SearchBox.tsx", "", "export function SearchBox() {\n  return <input type=\"search\" placeholder=\"Search\" />;\n}\n"),
            edit("app/page.tsx", "import { ProductList } from \"../components/ProductList\";\n", "import { ProductList } from \"../components/ProductList\";\nimport { SearchBox } from \"../components/SearchBox\";\n"),
            edit("app/page.tsx", "      <ProductList />\n", "      <SearchBox />\n      <ProductList />\n"),
        ],
        &[("components/SearchBox.tsx", "type=\"search\""), ("app/page.tsx", "<SearchBox />")],
    );
    // 3. Errors handled in the helper.
    apply_and_undo(
        &root,
        "fetch errors",
        &[edit("lib/api.ts", "  return res.json();\n", "  if (!res.ok) throw new Error(`Products: ${res.status}`);\n  return res.json();\n")],
        &[("lib/api.ts", "if (!res.ok)")],
    );
    // 4. A new API route in a new folder.
    apply_and_undo(
        &root,
        "api route",
        &[edit("app/api/products/route.ts", "", "export async function GET() {\n  return Response.json([{ id: 1, name: \"Mug\" }]);\n}\n")],
        &[("app/api/products/route.ts", "Response.json")],
    );
    // 5. The config and the list, across files.
    apply_and_undo(
        &root,
        "images and prices",
        &[
            edit("next.config.js", "  reactStrictMode: true,\n", "  reactStrictMode: true,\n  images: { remotePatterns: [{ hostname: \"cdn.example.com\" }] },\n"),
            edit("components/ProductList.tsx", "<li key={p.id}>{p.name}</li>", "<li key={p.id}>\n          {p.name} · {p.price}\n        </li>"),
        ],
        &[("next.config.js", "remotePatterns"), ("components/ProductList.tsx", "{p.price}")],
    );
}

#[test]
fn a_file_changed_after_the_diff_was_shown_is_never_written_over() {
    let dir = tempfile::tempdir().unwrap();
    let root = next(dir.path());
    let folder = Folder::index(&root).unwrap();
    let edits = [edit("lib/api.ts", "  return res.json();\n", "  return (await res.json()) ?? [];\n")];
    let shown = folder.preview(&edits).unwrap();
    // The person saves the file after the diff was shown; the edit still fits it, but it isn't the file shown.
    let theirs = "// cached\nexport async function getProducts() {\n  const res = await fetch(\"/api/products\");\n  return res.json();\n}\n";
    fs::write(root.join("lib/api.ts"), theirs).unwrap();
    assert_eq!(folder.apply_shown(&edits, "sh-1", &shown.hash).unwrap_err().why, "A file has changed since, so nothing was written.");
    assert_eq!(fs::read_to_string(root.join("lib/api.ts")).unwrap(), theirs);
    assert!(!root.join(UNDO_ROOT).join("undo").exists() || fs::read_dir(root.join(UNDO_ROOT).join("undo")).unwrap().count() == 0, "no undo copy for nothing");
    // Shown again, it applies.
    let again = folder.preview(&edits).unwrap();
    assert_ne!(again.hash, shown.hash);
    folder.apply_shown(&edits, "sh-1", &again.hash).unwrap();
    assert!(fs::read_to_string(root.join("lib/api.ts")).unwrap().starts_with("// cached\n"));
}

#[test]
fn nothing_is_ever_written_outside_the_folder() {
    let dir = tempfile::tempdir().unwrap();
    let root = laravel(dir.path());
    let other = next(dir.path());
    // A link inside the project to the other folder: never followed (a junction on Windows, which needs no rights).
    #[cfg(unix)]
    std::os::unix::fs::symlink(&other, root.join("linked")).unwrap();
    #[cfg(windows)]
    assert!(std::process::Command::new("cmd").arg("/C").arg("mklink").arg("/J").arg(root.join("linked")).arg(&other).output().unwrap().status.success());
    assert!(fs::symlink_metadata(root.join("linked")).unwrap().file_type().is_symlink(), "the link is there");
    assert!(root.join("linked/lib/api.ts").exists(), "and reaches the other folder");
    let everything = || files_under(dir.path());
    let before = everything();
    let folder = Folder::index(&root).unwrap();
    let outside = [
        edit("../storefront/app/page.tsx", "<h1>Products</h1>", "<h1>x</h1>"),
        edit("../outside.txt", "", "x"),
        edit("/tmp/outside.txt", "", "x"),
        edit("app/../../storefront/lib/api.ts", "", "x"),
        edit("linked/lib/api.ts", "  return res.json();\n", "x"),
        edit("linked/new.ts", "", "x"),
        edit("C:\\Windows\\win.ini", "", "x"),
        edit("~/.ssh/config", "", "x"),
        edit(".env", "", "x"),
        edit(".git/hooks/pre-commit", "", "x"),
        edit("routes\\..\\..\\outside.php", "", "x"),
    ];
    for bad in &outside {
        let edits = [edit("routes/web.php", "Route::get", "Route::any"), bad.clone()];
        assert!(folder.preview(&edits).is_err(), "{}: refused before anything is shown", bad.path);
        assert!(folder.apply(&edits, "sh-bad").is_err(), "{}: refused", bad.path);
    }
    assert_eq!(everything(), before, "nothing written anywhere, the project itself included");
    assert!(!dir.path().join("outside.txt").exists());
}

#[test]
fn no_env_file_key_or_certificate_ever_goes_with_a_look() {
    let dir = tempfile::tempdir().unwrap();
    for root in [laravel(dir.path()), next(dir.path())] {
        let folder = Folder::index(&root).unwrap();
        assert!(folder.files().iter().all(|f| !f.contains(".env") || f.ends_with(".env.example")), "never listed: {:?}", folder.files());
        assert!(folder.files().iter().all(|f| !f.ends_with(".key") && !f.ends_with(".pem")));
        assert!(folder.search(SECRET, 30).is_empty(), "never searched");
        // Pinned, named in the question and in the window's title: still never sent.
        let pinned: Vec<String> = [".env", ".env.local", "storage/oauth-private.key", "certs/localhost.pem", "../shop-admin/.env"].map(String::from).to_vec();
        for (question, title) in [("What is in .env and .env.local?", ".env — shop-admin"), ("Read oauth-private.key and localhost.pem", "localhost.pem — storefront"), ("", "")] {
            let files = folder.files_for(question, title, &pinned);
            let message = ClientMessage::ScreenHelp(Box::new(request(question, None, None, (!files.is_empty()).then_some(ScreenProject { connected: true, files }))));
            let sent = message.frame(1);
            assert!(!sent.contains(SECRET), "{question:?}: a secret went");
        }
        // A file that names the secret's file still goes (its own text is the person's code), never the secret's text.
        let files = folder.files_for("routes", "web.php", &[]);
        assert!(files.iter().all(|f| !f.text.contains(SECRET)));
    }
}

#[test]
fn a_look_takes_eight_files_and_48_kb_at_most_whole() {
    let dir = tempfile::tempdir().unwrap();
    let root = laravel(dir.path());
    // Twelve controllers the person pinned, 5 KB each: eight go (40 KB), each whole.
    let pinned: Vec<String> = (1..=12).map(|n| format!("app/Http/Controllers/Report{n}Controller.php")).collect();
    for path in &pinned {
        write(&root, &[(path, &format!("<?php\n// {}\n", "x".repeat(5 * 1024)))]);
    }
    let folder = Folder::index(&root).unwrap();
    let project = project_for(Some(&folder), false, "", "", &pinned).unwrap();
    assert!(project.connected);
    assert_eq!(project.files.len(), FILES_PER_QUESTION);
    assert_eq!(project.files.iter().map(|f| f.path.as_str()).collect::<Vec<_>>(), pinned[..FILES_PER_QUESTION].iter().map(String::as_str).collect::<Vec<_>>(), "the first ones pinned");
    let bytes: usize = project.files.iter().map(|f| f.text.len()).sum();
    assert!(bytes <= BYTES_PER_LOOK, "{bytes} bytes");
    for file in &project.files {
        assert_eq!(file.text, fs::read_to_string(root.join(&file.path)).unwrap(), "{}: whole, never cut", file.path);
    }
    // A file larger than what is left is passed over for a smaller one after it; one larger than 48 KB never goes.
    write(&root, &[("app/Huge.php", &"y".repeat(BYTES_PER_LOOK + 1)), ("app/Big.php", &"z".repeat(44 * 1024)), ("app/Small.php", "<?php\n")]);
    let folder = Folder::index(&root).unwrap();
    let sent = project_for(Some(&folder), false, "", "", &["app/Huge.php".into(), "app/Big.php".into(), pinned[0].clone(), "app/Small.php".into()]).unwrap();
    assert_eq!(sent.files.iter().map(|f| f.path.as_str()).collect::<Vec<_>>(), ["app/Big.php", "app/Small.php"]);
    // The message as it goes: the relay's limits hold (project_too_large is above them).
    let message = ClientMessage::ScreenHelp(Box::new(request("Why is this slow?", None, None, Some(project))));
    let value: serde_json::Value = serde_json::from_str(&message.frame(1)).unwrap();
    let files = value["project"]["files"].as_array().unwrap();
    assert!(files.len() <= 8 && files.iter().map(|f| f["text"].as_str().unwrap().len()).sum::<usize>() <= 48 * 1024);
    assert!(files.iter().all(|f| f["path"].as_str().unwrap().chars().count() <= 300));
    assert_eq!(value["project"]["connected"], true);
    // No Go deeper left: the same look goes without the folder.
    assert!(project_for(Some(&folder), true, "", "", &pinned).is_none());
}

#[test]
fn a_change_answer_s_time_line_reaches_the_card_as_the_relay_wrote_it() {
    // The relay's own table and closing sentence (services/assist-relay/PROTOCOL.md `screen_answer`); the app adds,
    // cuts or rewords nothing.
    let say = "I'd add an optional ⟦phone⟧ rule to the ⟦validation⟧ and save it with the user. I've written this without going through the whole project. The logic is right. To make it exact and tested, I'd need about 30 to 60 minutes after the call.";
    let frame = serde_json::json!({
        "type": "screen_answer", "seq": 41, "suggestion_id": "9b2-1", "intent": "change", "say": say,
        "where": "In app/Http/Controllers/UserController.php, in the store method.",
        "plan": [{"file": "app/Http/Controllers/UserController.php", "change": "+1 line"}],
        "code": [{"language": "php", "code": "'phone' => ['nullable', 'string', 'max:20'],", "file_hint": "app/Http/Controllers/UserController.php", "note": null}],
        "open_next": null, "scroll_down": false, "estimate": {"min_minutes": 30, "max_minutes": 60}, "truncated": false, "looks_left": 59,
        "edits": [{"path": "app/Http/Controllers/UserController.php", "find": "'email' => ['required', 'email', 'unique:users'],", "replace": "'email' => ['required', 'email', 'unique:users'],\n            'phone' => ['nullable', 'string', 'max:20'],"}]
    })
    .to_string();
    let (_, message) = parse(&frame).unwrap();
    assert!(matches!(message, ServerMessage::ScreenAnswer(_)));
    let card = relay_message(&message, None).unwrap();
    assert_eq!(card["say"], say, "the Say tab's words, the time line last, as sent");
    assert!(card["say"].as_str().unwrap().ends_with("The logic is right. To make it exact and tested, I'd need about 30 to 60 minutes after the call."));
    assert_eq!((card["estimate"]["min_minutes"].as_u64(), card["estimate"]["max_minutes"].as_u64()), (Some(30), Some(60)));
    assert_eq!(card["edits"][0]["path"], "app/Http/Controllers/UserController.php");
}
