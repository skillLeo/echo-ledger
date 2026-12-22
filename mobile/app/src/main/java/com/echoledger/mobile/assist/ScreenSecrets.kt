package com.echoledger.mobile.assist

/**
 * Screen help's secrets check (V23-28, the desktop's screens/secrets.rs rule for rule): before a request goes to the
 * relay, the text the phone can read (the typed question; the phone has no reader for the picture's own words) is
 * checked for the strong shapes of a secret: a private key block, a cloud or API key, a `password=` line, an address with
 * its password (`postgres://app:…@db`), an environment file's secret or token line. A match makes the card ask whether
 * to send it anyway first ([ScreenLooks]). Only strong patterns: a word like "password" alone never asks. Nothing found
 * here is kept or logged.
 */
object ScreenSecrets {
    private val PATTERNS: List<Regex> = listOf(
        // A private key block (PEM, OpenSSH, PGP).
        """-----BEGIN (?:[A-Z]+ )*PRIVATE KEY(?: BLOCK)?-----""",
        // AWS access key ids.
        """\b(?:AKIA|ASIA)[0-9A-Z]{16}\b""",
        // GitHub tokens.
        """\bgh[pousr]_[A-Za-z0-9]{36,}\b""",
        """\bgithub_pat_[A-Za-z0-9_]{22,}\b""",
        // Slack tokens.
        """\bxox[abprs]-[A-Za-z0-9-]{10,}""",
        // Stripe secret and restricted keys.
        """\b(?:sk|rk)_(?:live|test)_[A-Za-z0-9]{16,}\b""",
        // AI provider keys (sk-…, sk-ant-…).
        """\bsk-(?:ant-|proj-)?[A-Za-z0-9_-]{20,}""",
        // Google API keys.
        """\bAIza[0-9A-Za-z_-]{35}\b"""
    ).map(::Regex)

    /**
     * A password given its value on the line (`password=…`, `"password": "…"`, `DB_PASSWORD=…`, `Pwd=…;`): the value
     * quoted, or written out as it is. Groups: the word, the separator, then the quoted value (double or single), or the
     * value written out (judged by [unquotedIsSecret]).
     */
    private val PASSWORD =
        Regex("""(?i)(password|passwd|pwd)["']?\s*([:=])\s*(?:"([^"\s*•]{4,})"|'([^'\s*•]{4,})'|([^\s"'*•,;&]+))""")

    /** A database or service address with its password in it (`postgres://app:…@db:5432/shop`): group 1 is the password. */
    private val URL_PASSWORD = Regex("""(?i)\b[a-z][a-z0-9+.-]*://[^\s:/@]*:([^\s@/]+)@[^\s@/]""")

    /**
     * An environment file's line (an editor's line number, spaces and `export` may come first): group 1 the name, group 2
     * the `=` with any spaces around it, group 3 the value.
     */
    private val ENV_ASSIGNMENT = Regex("""(?m)^[ \t]*(?:\d+[ \t]+)?(?:export[ \t]+)?([A-Z][A-Z0-9_]*)([ \t]*=[ \t]*)(\S+)""")

    /**
     * The names of an environment file's secrets: these, or any name ending in `_` and one of them (`JWT_SECRET`,
     * `GITHUB_TOKEN`, `AWS_SECRET_ACCESS_KEY`); and Laravel's `APP_KEY`.
     */
    private val SECRET_NAMES = listOf("SECRET", "TOKEN", "SECRET_KEY", "API_KEY", "PRIVATE_KEY", "ACCESS_KEY")

    /** What comes before the key on an environment file's line, as a screenshot shows it: spaces, a line number, `export`. */
    private val ENV_LINE = Regex("""^\s*(?:\d+\s+)?(?:export\s+)?$""")

    /** A field read (`req.body.password`, `$this->password` aside): names joined by dots. */
    private val FIELD = Regex("""^\$?[A-Za-z_]\w*(?:\.[A-Za-z_]\w*)+$""")

    /** Types a password is declared with (`password: string`, `def f(password: str)`). */
    private val TYPES = setOf("str", "&str", "string", "String", "Secret", "SecretString", "CharSequence")

    /** Words that are no value at all. */
    private val NO_VALUE = setOf("null", "none", "true", "false", "undefined", "nil")

    private fun isAsciiLetter(c: Char) = c in 'a'..'z' || c in 'A'..'Z'

    private fun isAsciiAlnum(c: Char) = isAsciiLetter(c) || c in '0'..'9'

    private fun isName(text: String): Boolean =
        text.isNotEmpty() && (isAsciiLetter(text[0]) || text[0] == '_') && text.all { isAsciiAlnum(it) || it == '_' }

    /**
     * A value that only stands for one kept elsewhere: `${SECRET}`, `$DB_PASS`, `{{ secrets.TOKEN }}`, a format string's
     * `{password}`, `%s`, `<password>`, or one masked (`***`, `••••`).
     */
    private fun placeholder(value: String): Boolean {
        val v = value.trim('"', '\'')
        return v.isEmpty() ||
            v.startsWith("\${") ||
            v.startsWith("{{") ||
            (v.startsWith("{") && v.endsWith("}") && v.length >= 2 && isName(v.substring(1, v.length - 1))) ||
            v.startsWith("%") ||
            (v.startsWith("$") && isName(v.substring(1))) ||
            (v.startsWith("<") && v.endsWith(">")) ||
            v.all { it == '*' || it == '•' }
    }

    /**
     * A variable named after the password (`hashedPassword`, `new_password`, `passwordHash`): letters and underscores
     * only, the key word in it, joined to more as names are (a lower-case letter then an upper-case one, or an underscore
     * between letters). `rootpassword` or `secretpassword` has no joint: a value. A password with digits or symbols is
     * never one.
     */
    private fun namedAfter(value: String, word: String): Boolean {
        val joint = value.zipWithNext().any { (a, b) -> a in 'a'..'z' && b in 'A'..'Z' } ||
            value.windowed(3).any { isAsciiLetter(it[0]) && it[1] == '_' && isAsciiLetter(it[2]) }
        return value.length > word.length &&
            joint &&
            value.all { isAsciiLetter(it) || it == '_' } &&
            value.lowercase().contains(word.lowercase())
    }

    /**
     * Whether the unquoted value after a password key is one. Only clear code shapes are not:
     * - the key word itself (`password=password`, `login(password=password)`);
     * - a type after `:` (`password: string`, `password: Option<String>`);
     * - a name closing a parameter list (`check(password=pw)`);
     * - a call, an index, a method or a field (`getenv(…)`, `os.environ[…]`, `$request->input(…)`, `req.body.password`),
     *   a variable (`$password`, `${SECRET}`) or a word such as `null`;
     * - a variable named after it ([namedAfter]), only for a key with a lower-case letter: an all-caps key always holds a
     *   value, whatever comes before it or separates it.
     *
     * A connection string's password (`Server=x;Pwd=abc;`, `?user=a&password=b`) and anything on an environment file's
     * line that isn't a call, an index or a variable are always values, as is every other word; but never one standing
     * for a value kept elsewhere ([placeholder]: `Pwd={password};`, `password={password}`).
     */
    private fun unquotedIsSecret(text: String, word: MatchGroup, separator: String, value: MatchGroup): Boolean {
        val v = value.value
        val wordStart = word.range.first
        val wordEnd = word.range.last + 1
        val lineStart = text.lastIndexOf('\n', (wordStart - 1).coerceAtLeast(0)).let { if (wordStart == 0 || it < 0) 0 else it + 1 }
        // The whole key the word ends (`db_password`, `MYSQL_PWD`, `PGPASSWORD`).
        var keyStart = wordStart
        while (keyStart > lineStart && (isAsciiAlnum(text[keyStart - 1]) || text[keyStart - 1] == '_')) keyStart--
        val beforeKey = if (keyStart > lineStart) text[keyStart - 1] else null
        val after = text.getOrNull(value.range.last + 1)
        val tight = text.substring(wordEnd, value.range.first).trimStart('"', '\'') == "="
        val connection = separator == "=" && (beforeKey in setOf(';', '&', '?') || (tight && after in setOf(';', '&')))
        if (connection) return v.codePointCount(0, v.length) >= 3 && !v.startsWith("$") && !placeholder(v)
        if (v.codePointCount(0, v.length) < 4) return false
        val bare = v.removeSuffix(")")
        if (bare.lowercase() in NO_VALUE || bare.equals(word.value, ignoreCase = true)) return false
        if (separator == ":" && (bare in TYPES || bare.startsWith("Option<"))) return false
        val before = text.substring(lineStart, wordStart)
        val inParameters = before.count { it == '(' } > before.count { it == ')' }
        if (v.endsWith(")") && inParameters && isName(bare)) return false
        if (v.contains('(') || v.contains('[') || v.contains("->") || v.startsWith("\${") ||
            (v.startsWith("$") && isName(v.substring(1)))
        ) {
            return false
        }
        // A variable named after it is code, but never for an all-caps key (`DB_PASSWORD=MyPasswordValue`).
        val lowerKey = text.substring(keyStart, wordEnd).any { it in 'a'..'z' }
        if (lowerKey && namedAfter(bare.trimEnd(';'), word.value)) return false
        val envLine = separator == "=" && ENV_LINE.matches(text.substring(lineStart, keyStart))
        return !placeholder(v) && (envLine || !FIELD.matches(v))
    }

    /** An address that carries its password (`scheme://user:password@host`), never one standing for it elsewhere. */
    private fun showsUrlPassword(text: String): Boolean =
        URL_PASSWORD.findAll(text).any { m -> m.groups[1]?.let { !placeholder(it.value) } == true }

    /**
     * An environment file's secret or token line with its value (`JWT_SECRET=…`, `GITHUB_TOKEN=…`, `APP_KEY=base64:…`):
     * never an empty one, one standing for a value kept elsewhere, or code reading it (a call, an index, or a field after
     * a spaced `=`, as code writes it; an environment file's `KEY=a.b.c` is a value).
     */
    private fun showsEnvSecret(text: String): Boolean = ENV_ASSIGNMENT.findAll(text).any { m ->
        val name = m.groupValues[1]
        val equals = m.groupValues[2]
        val value = m.groupValues[3]
        val named = name == "APP_KEY" || SECRET_NAMES.any { s -> name == s || (name.endsWith(s) && name.removeSuffix(s).endsWith("_")) }
        val quoted = value.startsWith("\"") || value.startsWith("'")
        val v = value.trimEnd(';').trim('"', '\'')
        val field = equals != "=" && !quoted && FIELD.matches(v)
        named &&
            v.codePointCount(0, v.length) >= 4 &&
            !placeholder(v) &&
            v.lowercase() !in NO_VALUE &&
            !v.contains('(') &&
            !v.contains('[') &&
            !v.contains("->") &&
            !field
    }

    private fun showsPassword(text: String): Boolean = PASSWORD.findAll(text).any { m ->
        val word = m.groups[1] ?: return@any false
        val separator = m.groups[2] ?: return@any false
        m.groups[3] != null || m.groups[4] != null || m.groups[5]?.let { unquotedIsSecret(text, word, separator.value, it) } == true
    }

    /** Whether [text] shows something with a secret's strong shape. */
    fun looksSecret(text: String): Boolean = text.isNotEmpty() &&
        (PATTERNS.any { it.containsMatchIn(text) } || showsPassword(text) || showsUrlPassword(text) || showsEnvSecret(text))
}
