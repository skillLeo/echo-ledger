"""Runs one job of a GitHub workflow of this repository on another Linux machine: the commands stand in .github/workflows only.

  python3 .circleci/run-job.py <workflow> <job> [--pick mode=plain]... [--matrix '{"label": "…"}'] [--each crate=<glob>] [--part 1/2]
                               [--asked] [--also <job>] [--env NAME=value]... [--may-lack]

It reads .github/workflows/<workflow>.yml and does the job's steps in their order, as GitHub does: a step's `run` with its
`env`, `if`, `working-directory`, `shell`, `timeout-minutes` and `continue-on-error`; the outputs of a step; and what the few
actions we use stand for (ACTIONS below). An action, a function or a shell it does not know stops the job, so nothing is
left out unseen. The `if` of the job itself is not asked: whoever starts the job wants it.

--pick chooses one combination of the job's matrix, with what `include` adds to it. --matrix gives the values by hand, for a
matrix that another job works out. --each does the steps once for every folder found. --part leaves only every second (third, …)
test file in web/phpunit.xml of this checkout, dealt out in turn from their sorted list as web-mariadb.yml does it. --asked runs only
what the commit's own message names (ASKED below). --also does another job of the same workflow first, on the same machine. --may-lack:
a branch without that workflow has nothing to run, which is no fault.

What it leaves in $JOB_OUT (or /tmp/job): kept/ (what upload-artifact keeps), done/<workflow>.<job>/<name>.json (how it ended,
for a job that needs this one; it is looked for in $JOB_BEFORE) and result.txt (the steps, and the end of a failed one's log).
"""
import argparse, fnmatch, glob, hashlib, json, math, os, re, shutil, signal, subprocess, sys, time, urllib.request

ROOT = os.path.realpath(os.path.join(os.path.dirname(os.path.realpath(__file__)), ".."))
OUT = os.environ.get("JOB_OUT", "/tmp/job")
BEFORE = os.environ.get("JOB_BEFORE", "/tmp/jobs-before")
TEMP = os.path.join(OUT, "temp")

# Loaded by its version, and only with this checksum.
COMPOSER = ("https://getcomposer.org/download/2.11.4/composer.phar", "564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de")
RUSTUP = ("https://static.rust-lang.org/rustup/archive/1.29.4/x86_64-unknown-linux-gnu/rustup-init", "dd881cd289f588cae10e098b675fe77e2dc66cba7246a2ef2381f33a0f363c13")


class Wrong(Exception):
    """Something that this script cannot do as GitHub would."""


# ---------------------------------------------------------------- ${{ … }}

TOKEN = re.compile(r"\s*(?:('(?:[^']|'')*')|(\d+(?:\.\d+)?)|([A-Za-z_][\w-]*(?:\.[\w-]+)*)|(\|\||&&|==|!=|[!(),]))")


def tokens(text):
    out, at = [], 0
    text = text.strip()
    while at < len(text):
        found = TOKEN.match(text, at)
        if not found:
            raise Wrong(f"an expression this script cannot read: {text}")
        out.append(found.group(1) or found.group(2) or found.group(3) or found.group(4))
        at = found.end()
    return out


def words(value):
    """A value as GitHub writes it into a text."""
    if value is None:
        return ""
    if isinstance(value, bool):
        return "true" if value else "false"
    return value if isinstance(value, str) else json.dumps(value)


def same(a, b):
    if isinstance(a, str) and isinstance(b, str):
        return a.lower() == b.lower()
    if type(a) is type(b):
        return a == b

    def number(value):
        if value is None or value == "":
            return 0
        try:
            return float(value)
        except (TypeError, ValueError):
            return math.nan
    return number(a) == number(b)


class Expression:
    """`||`, `&&`, `==`, `!=`, `!`, brackets, texts, numbers, names, and the functions in `call`."""

    def __init__(self, text, known, state):
        self.left, self.known, self.state, self.asked = tokens(text), known, state, False

    def value(self):
        got = self.either()
        if self.left:
            raise Wrong(f"an expression this script cannot read, at {self.left[0]}")
        return got

    def take(self, *wanted):
        if self.left and self.left[0] in wanted:
            return self.left.pop(0)
        return None

    def either(self):
        got = self.both()
        while self.take("||"):
            other = self.both()
            got = got or other
        return got

    def both(self):
        got = self.equal()
        while self.take("&&"):
            other = self.equal()
            got = got and other
        return got

    def equal(self):
        got = self.one()
        while sign := self.take("==", "!="):
            got = same(got, self.one()) == (sign == "==")
        return got

    def one(self):
        if self.take("!"):
            return not self.one()
        if self.take("("):
            got = self.either()
            if not self.take(")"):
                raise Wrong("a bracket that is not closed")
            return got
        if not self.left:
            raise Wrong("an expression that ends too early")
        word = self.left.pop(0)
        if word[0] == "'":
            return word[1:-1].replace("''", "'")
        if word[0].isdigit():
            return float(word) if "." in word else int(word)
        if word in ("true", "false", "null"):
            return {"true": True, "false": False, "null": None}[word]
        if self.take("("):
            given = []
            while not self.take(")"):
                given.append(self.either())
                self.take(",")
            return self.call(word, given)
        if not re.match(r"[A-Za-z_]", word):
            raise Wrong(f"an expression this script cannot read, at {word}")
        got = self.known
        for part in word.split("."):
            got = got.get(part) if isinstance(got, dict) else None
        if word.split(".")[0] not in self.known:
            raise Wrong(f"this script does not know {word}")
        return got

    def call(self, name, given):
        if name in ("success", "failure", "always", "cancelled"):
            self.asked = True
            return {"success": self.state == "success", "failure": self.state == "failure", "always": True, "cancelled": False}[name]
        if name == "startsWith":
            return words(given[0]).lower().startswith(words(given[1]).lower())
        if name == "fromJSON":
            return json.loads(given[0])
        raise Wrong(f"this script does not know the function {name}()")


def filled(text, known, state="success"):
    """A value of the workflow with every ${{ … }} filled in."""
    if not isinstance(text, str):
        return words(text)
    return re.sub(r"\$\{\{(.*?)\}\}", lambda found: words(Expression(found.group(1), known, state).value()), text, flags=re.S)


def wanted(condition, known, state):
    """Whether a step runs. As on GitHub, one that does not ask for the state itself runs only while all went well."""
    if condition is None:
        return state == "success"
    text = words(condition).strip()
    inside = re.fullmatch(r"\$\{\{(.*)\}\}", text, flags=re.S)
    expression = Expression(inside.group(1) if inside else text, known, state)
    got = bool(expression.value())
    return got if expression.asked else got and state == "success"


# ---------------------------------------------------------------- the matrix

def combinations(matrix):
    """Every combination of a job's matrix, as GitHub makes them."""
    axes = {name: values for name, values in matrix.items() if name not in ("include", "exclude")}
    made = [{}] if axes else []
    for name, values in axes.items():
        made = [{**one, name: value} for one in made for value in values]
    made = [one for one in made if not any(all(one.get(k) == v for k, v in out.items()) for out in matrix.get("exclude", []))]
    alone = []
    for more in matrix.get("include", []):
        fits = [one for one in made if all(one[k] == v for k, v in more.items() if k in axes)]
        for one in fits:
            one.update(more)
        if not fits:
            alone.append(dict(more))
    return made + alone


def picked(job, picks):
    fits = [one for one in combinations((job.get("strategy") or {}).get("matrix") or {}) if all(words(one.get(k)) == v for k, v in picks.items())]
    if len(fits) != 1:
        raise Wrong(f"{len(fits)} combinations of the job's matrix fit {picks}, not one")
    return fits[0]


# ---------------------------------------------------------------- what the actions stand for

def sh(command, **more):
    subprocess.run(["bash", "-eo", "pipefail", "-c", command], check=True, cwd=ROOT, **more)


def loaded(url, checksum=None, to=None):
    """A file from the web, in three tries. With a checksum, only that very file."""
    for turn in (1, 2, 3):
        try:
            with urllib.request.urlopen(url, timeout=60) as answer:
                data = answer.read()
            break
        except OSError as fault:
            print(f"Try {turn} of 3: {url}: {fault}", flush=True)
            if turn == 3:
                raise Wrong(f"{url} could not be loaded")
            time.sleep(turn * 10)
    if checksum and hashlib.sha256(data).hexdigest() != checksum:
        raise Wrong(f"{url} is not the file that was chosen: its checksum differs")
    if to:
        with open(to, "wb") as out:
            out.write(data)
        os.chmod(to, 0o755)
    return data


# Which package brings an extension; the others are a part of PHP's own (php<version>-common and -cli).
PHP_PACKAGE = {"bcmath": "bcmath", "gd": "gd", "intl": "intl", "mbstring": "mbstring", "pdo_mysql": "mysql", "pdo_sqlite": "sqlite3", "sqlite3": "sqlite3", "zip": "zip", "exif": None, "fileinfo": None, "sodium": None}


def php(job, given):
    version = given["php-version"]
    asked = [one.strip() for one in given["extensions"].split(",")]
    if unknown := [one for one in asked if one not in PHP_PACKAGE]:
        raise Wrong(f"no package is known for the PHP extension {', '.join(unknown)}")
    if given.get("coverage", "none") != "none":
        raise Wrong("this script brings no coverage driver")
    packages = sorted({"cli", "curl", "opcache", "readline", "xml", *(PHP_PACKAGE[one] for one in asked if PHP_PACKAGE[one])})
    sh("for try in 1 2 3; do sudo timeout 100 add-apt-repository -y --no-update ppa:ondrej/php && exit 0; sleep $((try * 10)); done; exit 1")
    sh("bash .github/scripts/apt-install.sh " + " ".join(f"php{version}-{one}" for one in packages))
    settings = "\n".join(one.strip() for one in given.get("ini-values", "").split(",")) + "\n"
    subprocess.run(["sudo", "tee", f"/etc/php/{version}/cli/conf.d/99-run-job.ini"], input=settings.encode(), stdout=subprocess.DEVNULL, check=True)
    sh(f"sudo update-alternatives --set php /usr/bin/php{version}")
    there = {one.lower() for one in subprocess.run(["php", "-m"], capture_output=True, text=True, check=True).stdout.split()}
    if missing := [one for one in asked if one.lower() not in there]:
        raise Wrong(f"PHP came without {', '.join(missing)}")
    loaded(*COMPOSER, to=os.path.join(job.tools, "composer"))
    sh("php -v; composer --version", env=job.env())


def node(job, given):
    if given["node-version"] != "lts/*":
        raise Wrong(f"this script brings only Node's lts/*, not {given['node-version']}")
    version = next(one["version"] for one in json.loads(loaded("https://nodejs.org/dist/index.json")) if one["lts"])
    name = f"node-{version}-linux-x64"
    sums = loaded(f"https://nodejs.org/dist/{version}/SHASUMS256.txt").decode()
    checksum = next(line.split()[0] for line in sums.splitlines() if line.endswith(f" {name}.tar.xz"))
    archive = os.path.join(job.tools, "node.tar.xz")
    loaded(f"https://nodejs.org/dist/{version}/{name}.tar.xz", checksum, archive)
    sh(f"tar -xJf '{archive}' -C '{job.tools}'")
    job.path.insert(0, os.path.join(job.tools, name, "bin"))
    sh("node --version", env=job.env())


def rust(job, given):
    if unknown := set(given) - {"toolchain", "components"}:
        raise Wrong(f"this script does not know {', '.join(sorted(unknown))} of the Rust action")
    job.path.insert(0, os.path.expanduser("~/.cargo/bin"))
    if not shutil.which("rustup", path=job.env()["PATH"]):
        start = os.path.join(job.tools, "rustup-init")
        loaded(*RUSTUP, to=start)
        sh(f"'{start}' -y --no-modify-path --profile minimal --default-toolchain none")
    more = "".join(f" --component {one.strip()}" for one in given.get("components", "").split(",") if one.strip())
    sh(f"rustup toolchain install {given['toolchain']} --profile minimal --no-self-update{more} && rustup default {given['toolchain']} && rustc -V", env=job.env())


def keep(job, given):
    """upload-artifact: the files are put into kept/<name>/, from where the machine's own service takes them."""
    to = os.path.join(OUT, "kept", given["name"])
    found = [one for one in given["path"].splitlines() if one.strip() and os.path.exists(os.path.join(ROOT, one.strip()))]
    if not found and given.get("if-no-files-found", "warn") == "error":
        raise Wrong(f"nothing to keep for {given['name']}")
    for one in found:
        one = os.path.join(ROOT, one.strip())
        if os.path.isdir(one):
            shutil.copytree(one, to, dirs_exist_ok=True)
        else:
            os.makedirs(to, exist_ok=True)
            shutil.copy(one, to)


def fetch(job, given):
    """download-artifact, of the jobs before this one."""
    if set(given) - {"pattern", "path", "merge-multiple"} or given.get("merge-multiple") != "true":
        raise Wrong("this script downloads only with a pattern, and into one folder")
    os.makedirs(os.path.join(ROOT, given["path"]), exist_ok=True)
    for one in sorted(glob.glob(os.path.join(BEFORE, "kept", "*"))):
        if fnmatch.fnmatch(os.path.basename(one), given["pattern"]):
            shutil.copytree(one, os.path.join(ROOT, given["path"]), dirs_exist_ok=True)


def nothing(job, given):
    pass


ACTIONS = {
    "actions/checkout": nothing,  # The machine's service has checked the commit out already.
    "Swatinem/rust-cache": nothing,  # Speed only; the machine's service may keep the folders itself.
    "actions/setup-node": node,
    "shivammathur/setup-php": php,
    "dtolnay/rust-toolchain": rust,
    "actions/upload-artifact": keep,
    "actions/download-artifact": fetch,
}


# ---------------------------------------------------------------- the job

class Job:
    def __init__(self, workflow, name, matrix):
        import yaml
        with open(os.path.join(ROOT, ".github", "workflows", f"{workflow}.yml"), encoding="utf-8") as file:
            self.flow = yaml.safe_load(file)
        if name not in self.flow["jobs"]:
            raise Wrong(f"{workflow}.yml has no job {name}: it has {', '.join(self.flow['jobs'])}")
        self.workflow, self.job, self.name = workflow, self.flow["jobs"][name], name
        self.matrix = matrix(self.job) if callable(matrix) else matrix
        self.state, self.said, self.outputs, self.path, self.exported = "success", [], {}, [], {}
        self.tools = os.path.join(OUT, "tools")
        for folder in (TEMP, self.tools):
            os.makedirs(folder, exist_ok=True)
        self.path.append(self.tools)
        self.until = time.monotonic() + 60 * float(self.job.get("timeout-minutes", 60))
        branch = os.environ.get("CIRCLE_BRANCH") or "a-branch"
        sha = subprocess.run(["git", "rev-parse", "HEAD"], cwd=ROOT, capture_output=True, text=True).stdout.strip()
        # Always a push to a working branch, never a run by hand or by the clock.
        self.github = {"event_name": "push", "event": {}, "ref": f"refs/heads/{branch}", "ref_name": branch, "sha": sha, "run_number": os.environ.get("CIRCLE_BUILD_NUM", "0")}
        self.fixed = {
            "CI": "true", "GITHUB_WORKSPACE": ROOT, "GITHUB_REF": self.github["ref"], "GITHUB_REF_NAME": branch, "GITHUB_SHA": sha, "GITHUB_EVENT_NAME": "push",
            "RUNNER_TEMP": TEMP, "RUNNER_OS": "Linux", "GITHUB_STEP_SUMMARY": os.path.join(OUT, "summary.md"),
        }
        self.flow_env = {}
        for given in (self.flow.get("env"), self.job.get("env")):
            self.flow_env.update({key: filled(value, self.known()) for key, value in (given or {}).items()})

    def known(self):
        return {"github": self.github, "inputs": {}, "matrix": self.matrix, "runner": {"temp": TEMP, "os": "Linux"}, "env": {**self.flow_env, **self.exported},
                "steps": self.outputs, "needs": self.needs(), "strategy": {}, "job": {"status": self.state}}

    def needs(self):
        """How the jobs before this one ended. One that never said so did not end well, nor did one of whose combinations some never said so."""
        names = self.job.get("needs") or []
        out = {}
        for name in [names] if isinstance(names, str) else names:
            ends = []
            for file in glob.glob(os.path.join(BEFORE, "done", f"{self.workflow}.{name}", "*.json")):
                with open(file) as read:
                    ends.append(json.load(read)["result"])
            matrix = (self.flow["jobs"][name].get("strategy") or {}).get("matrix") or {}
            known = isinstance(matrix, dict) and all(isinstance(one, list) for one in matrix.values())
            all_said = len(ends) >= (len(combinations(matrix)) if matrix and known else 1)
            out[name] = {"result": "skipped" if not ends else "success" if set(ends) == {"success"} and all_said else "failure", "outputs": {}}
        return out

    def env(self, step=None):
        env = {**os.environ, **self.fixed, **self.flow_env, **self.exported}
        env["PATH"] = os.pathsep.join([*self.path, os.environ["PATH"]])
        return {**env, **{key: filled(value, self.known(), self.state) for key, value in (step or {}).items()}}

    def run(self):
        for number, step in enumerate(self.job["steps"], 1):
            title = filled(step.get("name") or step.get("uses", "").split("@")[0] or step["run"].splitlines()[0], self.known(), self.state)
            if not wanted(step.get("if"), self.known(), self.state):
                print(f"\n=== {number}. {title}: not needed", flush=True)
                self.note(step, title, "skipped", 0, "", {})
                continue
            print(f"\n=== {number}. {title}", flush=True)
            start = time.monotonic()
            try:
                good, log, outputs = self.act(step) if "uses" in step else self.command(step, title, number)
            except (Wrong, subprocess.CalledProcessError, KeyError, OSError) as fault:
                good, log, outputs = False, f"{type(fault).__name__}: {fault}", {}
                print(log, flush=True)
            took = time.monotonic() - start
            print(f"=== {number}. {title}: {'done' if good else 'FAILED'} after {took:.0f} s", flush=True)
            self.note(step, title, "success" if good else "failure", took, log, outputs)
        return self.state == "success"

    def note(self, step, title, outcome, took, log, outputs):
        self.said.append((title, outcome, took, log))
        allowed = words(step.get("continue-on-error", False)) == "true"
        if step.get("id"):
            self.outputs[step["id"]] = {"outcome": outcome, "conclusion": "success" if allowed and outcome == "failure" else outcome, "outputs": outputs}
        if outcome == "failure" and not allowed:
            self.state = "failure"

    def act(self, step):
        name = step["uses"].split("@")[0]
        if name not in ACTIONS:
            raise Wrong(f"this script does not know the action {name}: add it to ACTIONS in .circleci/run-job.py")
        ACTIONS[name](self, {key: filled(value, self.known(), self.state) for key, value in (step.get("with") or {}).items()})
        return True, "", {}

    def command(self, step, title, number):
        text = filled(step["run"], self.known(), self.state).rstrip("\n")
        shell = step.get("shell")
        if shell not in (None, "bash"):
            raise Wrong(f"this script does not know the shell {shell}")
        script, log = os.path.join(TEMP, f"step-{number}.sh"), os.path.join(TEMP, f"step-{number}.log")
        with open(script, "w") as out:
            out.write(text + "\n")
        told = {key: os.path.join(TEMP, f"step-{number}.{key.lower()}") for key in ("GITHUB_OUTPUT", "GITHUB_ENV", "GITHUB_PATH")}
        for file in told.values():
            open(file, "w").close()
        folder = step.get("working-directory") or ((self.job.get("defaults") or {}).get("run") or {}).get("working-directory") or "."
        seconds = min(self.until - time.monotonic(), 60 * float(step.get("timeout-minutes", 360)))
        code = self.watched(["bash", "--noprofile", "--norc", "-eo", "pipefail", script] if shell else ["bash", "-e", script],
                            os.path.join(ROOT, filled(folder, self.known())), {**self.env(step.get("env")), **told}, log, seconds)
        self.exported.update(pairs(told["GITHUB_ENV"]))
        with open(told["GITHUB_PATH"]) as file:
            self.path[:0] = [line for line in file.read().splitlines() if line]
        with open(log, errors="replace") as file:
            return code == 0, file.read(), pairs(told["GITHUB_OUTPUT"])

    @staticmethod
    def watched(command, folder, env, log, seconds):
        """Runs it, shows what it says as it comes and keeps it; stops it with all it started when its time is over."""
        until = time.monotonic() + max(seconds, 1)
        with open(log, "wb") as kept:
            child = subprocess.Popen(command, cwd=folder, env=env, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, start_new_session=True)
            os.set_blocking(child.stdout.fileno(), False)
            late = ended = False
            while True:
                piece = child.stdout.read()
                if piece:
                    kept.write(piece)
                    sys.stdout.buffer.write(piece)
                    sys.stdout.buffer.flush()
                    if not ended:
                        continue
                if ended:
                    break
                # Its own end counts, not the end of something it left running (a server) that still holds the pipe. What it
                # said last may have come between the look at the pipe and this one: the pipe is read once more.
                if child.poll() is not None:
                    ended = True
                    continue
                if not late and time.monotonic() > until:
                    late = True
                    said = f"\n::error::Its time is over: stopped after {max(seconds, 1) / 60:.0f} minutes.\n".encode()
                    kept.write(said)
                    sys.stdout.buffer.write(said)
                    os.killpg(child.pid, signal.SIGKILL)
                time.sleep(0.2)
        return 1 if late else child.returncode


def pairs(path):
    """The lines name=value and name<<END … END of an output file."""
    out = {}
    with open(path) as file:
        lines = iter(file.read().splitlines())
    for line in lines:
        if not line:
            continue
        many = re.fullmatch(r"([\w-]+)<<(.+)", line)
        if many:
            value = []
            for inner in lines:
                if inner == many.group(2):
                    break
                value.append(inner)
            out[many.group(1)] = "\n".join(value)
        else:
            key, _, value = line.partition("=")
            out[key] = value
    return out


def only_part(number, of):
    """Pest has a --shard of its own, but in 4.7 it does not go together with --processes, which our workflows use."""
    web = os.path.join(ROOT, "web")
    every = sorted(os.path.relpath(one, web) for kind in ("Unit", "Feature") for one in glob.glob(os.path.join(web, "tests", kind, "**", "*Test.php"), recursive=True))
    mine = every[number - 1::of]
    # The longest file by far starts first: one process has it to itself while the others do the rest.
    mine.sort(key=lambda name: not name.endswith("/WorkspaceMigrationCycleTest.php"))
    with open(os.path.join(web, "phpunit.xml"), encoding="utf-8") as file:
        text = file.read()
    suite = "".join(f"<file>{one}</file>" for one in mine)
    text, found = re.subn(r"<testsuites>.*?</testsuites>", lambda _: f'<testsuites><testsuite name="This part">{suite}</testsuite></testsuites>', text, flags=re.S)
    if found != 1 or not mine:
        raise Wrong("web/phpunit.xml has no list of tests to take a part of")
    with open(os.path.join(web, "phpunit.xml"), "w", encoding="utf-8") as file:
        file.write(text)
    print(f"Part {number} of {of}: {len(mine)} of {len(every)} test files", flush=True)


def named(word):
    """What the commit's own message asks for: the lines `<word>: <path>`."""
    said = subprocess.run(["git", "log", "-1", "--format=%B"], cwd=ROOT, check=True, capture_output=True, text=True).stdout
    return {os.path.normpath(one) for one in re.findall(rf"^{word}: (\S+)$", said, flags=re.M)}


def chosen(word, every):
    asked = named(word)
    if not asked or asked - every:
        raise Wrong(f"the commit's message names nothing to run (a line `{word}: …`)" if not asked else f"not there: {', '.join(sorted(asked - every))}")
    print(f"Only {', '.join(sorted(asked))}", flush=True)
    return asked


def tests_under(folder, *patterns):
    return {os.path.relpath(one, folder) for pattern in patterns for one in glob.glob(os.path.join(folder, pattern), recursive=True)}


def asked_of_web(job):
    """`test: tests/…Test.php`. The other test files are taken out of this copy of the repository, so that every workflow runs
    these alone in its own way."""
    web = os.path.join(ROOT, "web")
    every = tests_under(web, "tests/**/*Test.php")
    for one in every - chosen("test", every):
        os.remove(os.path.join(web, one))
    for kind in ("Unit", "Feature"):
        os.makedirs(os.path.join(web, "tests", kind), exist_ok=True)


def asked_of_desktop(job):
    """`front: src/….test.tsx`. The others join the workflow's own list LEFT_OUT and stay where they are: some tests read the
    whole folder, and the types are asked of all of it."""
    every = tests_under(os.path.join(ROOT, "desktop"), "src/**/*.test.ts", "src/**/*.test.tsx")
    job.flow_env["LEFT_OUT"] = "\n".join([job.flow_env["LEFT_OUT"].rstrip("\n"), *(f"{one} | not asked for" for one in sorted(every - chosen("front", every)))]) + "\n"


ASKED = {"web": asked_of_web, "web-mariadb": asked_of_web, "desktop-tests": asked_of_desktop}


# ---------------------------------------------------------------- what is told at the end

FAULT = re.compile(r"^(?:FAILED |TYPES |RUST |::error::)|^\s*(?:FAILED|⨯) |^test .+ \.\.\. FAILED$|^error(?:\[|:)")


def result(jobs):
    """How every step ended; of a failed one the lines that name a fault, and the last lines of its log."""
    lines = []
    for job in jobs:
        lines.append(f"{job.workflow}, {job.name} {json.dumps(job.matrix, ensure_ascii=False)}: {'green' if job.state == 'success' else 'RED'}")
        for title, outcome, took, log in job.said:
            lines.append(f"  {outcome:8} {took:5.0f} s  {title}")
            if outcome == "failure":
                said = [re.sub(r"\x1b\[[0-9;]*m", "", line).rstrip() for line in log.splitlines()]
                faults = list(dict.fromkeys(line.strip() for line in said if FAULT.search(line)))
                lines += [f"    {line[:400]}" for line in faults[:100]]
                if len(faults) > 100:
                    lines.append(f"    and {len(faults) - 100} more")
                lines += ["    …", *[f"    {line[:400]}" for line in said[-25:]]]
    return "\n".join(lines) + "\n"


def main():
    ask = argparse.ArgumentParser()
    ask.add_argument("workflow")
    ask.add_argument("job")
    ask.add_argument("--pick", action="append", default=[])
    ask.add_argument("--matrix", default="")
    ask.add_argument("--each", default="")
    ask.add_argument("--part", default="")
    ask.add_argument("--asked", action="store_true")
    ask.add_argument("--also", action="append", default=[])
    ask.add_argument("--env", action="append", default=[])
    ask.add_argument("--may-lack", action="store_true")
    given = ask.parse_args()
    shutil.rmtree(OUT, ignore_errors=True)
    os.makedirs(os.path.join(OUT, "kept"))
    if given.may_lack and not os.path.exists(os.path.join(ROOT, ".github", "workflows", f"{given.workflow}.yml")):
        said = f"This branch has no .github/workflows/{given.workflow}.yml: nothing to run."
        print(said)
        with open(os.path.join(OUT, "result.txt"), "w") as out:
            out.write(said + "\n")
        return 0
    picks = dict(one.split("=", 1) for one in given.pick if one)
    matrices = [json.loads(given.matrix) if given.matrix else (lambda job: picked(job, picks)) if picks else {}]
    if given.each:
        key, pattern = given.each.split("=", 1)
        matrices = [{key: os.path.relpath(os.path.dirname(one), ROOT)} for one in sorted(glob.glob(os.path.join(ROOT, pattern, "Cargo.toml")))]
        if not matrices:
            raise Wrong(f"no folder fits {pattern}")
        if given.asked:
            asked = chosen(key, {one[key] for one in matrices})
            matrices = [one for one in matrices if one[key] in asked]
    if given.part:
        only_part(*map(int, given.part.split("/")))
    jobs = []
    plan = [(name, {}) for name in given.also] + [(given.job, matrix) for matrix in matrices]
    for name, matrix in plan:
        job = Job(given.workflow, name, matrix)
        job.flow_env.update(one.split("=", 1) for one in given.env)
        if given.asked and not given.each and name == given.job:
            ASKED[given.workflow](job)
        jobs.append(job)
        if len(plan) > 1:
            print(f"\n######## {name} {job.matrix or ''}", flush=True)
        job.run()
    good = all(job.state == "success" for job in jobs)
    folder = os.path.join(OUT, "done", f"{given.workflow}.{given.job}")
    os.makedirs(folder)
    with open(os.path.join(folder, re.sub(r"\W+", "-", " ".join([*given.pick, given.matrix, given.each, given.part])).strip("-") + ".json"), "w") as out:
        json.dump({"result": "success" if good else "failure"}, out)
    with open(os.path.join(OUT, "result.txt"), "w") as out:
        out.write(result(jobs))
    return 0 if good else 1


if __name__ == "__main__":
    try:
        sys.exit(main())
    except Wrong as fault:
        print(f"::error::{fault}", flush=True)
        os.makedirs(OUT, exist_ok=True)
        with open(os.path.join(OUT, "result.txt"), "w") as out:
            out.write(f"RED: {fault}\n")
        sys.exit(1)
