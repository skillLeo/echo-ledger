package com.echoledger.mobile.assist

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Screen help's secrets check (V23-28), the desktop's screens/secrets.rs lists case for case: strong shapes ask first,
 * code and the word "password" alone never do.
 */
class ScreenSecretsTest {
    /** Made-up secrets, put together at run time so no file holds a vendor-shaped key (secret scanners flag those). */
    private fun madeUp(): List<String> {
        val body = "0123456789abcdefghijABCDEFGHIJ012345"
        val dashes = "-".repeat(5)
        val privateKey = listOf("PRIVATE", "KEY").joinToString(" ")
        return listOf(
            "${dashes}BEGIN RSA $privateKey$dashes\nMIIEow",
            "${dashes}BEGIN OPENSSH $privateKey$dashes",
            "aws_access_key_id = ${listOf("AK", "IA").joinToString("")}IOSFODNN7EXAMPLE",
            "token: ${listOf("gh", "p").joinToString("")}_$body",
            "${listOf("xo", "xb").joinToString("")}-1234567890-abcdefghij",
            "STRIPE_SECRET=${listOf("sk", "live").joinToString("_")}_${body.take(24)}",
            "OPENAI_API_KEY=${listOf("sk", "proj").joinToString("-")}-$body",
            "key=${listOf("AI", "za").joinToString("")}${"Sy${body}x".take(35)}",
            "DB_PASSWORD=hunter2!",
            "\"password\": \"s3cret-value\"",
            "\$password = 'hunter2!';",
            "DB_PASSWORD=\"pa.ss(word)\"",
            // An environment file's line holds a value, never code, even one that reads like a word or a field; in a
            // screenshot its editor's line number and spaces may come first.
            "DB_PASSWORD=supersecret",
            "export MYSQL_PWD=supersecret",
            "  12  db_password = s3cret",
            "7 DB_PASSWORD=pass.word",
            // A bare word or one with digits or symbols is a value.
            "password=hunter",
            "Password=Summer2024",
            "password: hunter",
            // A connection string's password, however short or plain.
            "Server=x;Pwd=abc;",
            "Data Source=db;User Id=sa;Password=Summer;",
            "postgres://db?user=app&password=letmein&sslmode=require",
            // An address with its password in it, for any database or service.
            "DATABASE_URL=postgres://app:s3cretpw@db.internal:5432/shop",
            "mysql://root:hunter2@127.0.0.1/orders",
            "const uri = \"${listOf("mongodb", "srv").joinToString("+")}://admin:Pa55word@cluster0.mongodb.net/test\";",
            "REDIS_URL=redis://:cachepass@cache:6379/0",
            "amqp://guest:rabbitpw@queue:5672/",
            "postgresql://app:pa\$\$word@db/shop",
            // An environment file's secret and token lines, Laravel's key too.
            "APP_KEY=base64:c2VjcmV0LWtleS1mb3ItdGVzdGluZy1vbmx5LTEyMzQ1Ng==",
            "JWT_SECRET=zq81-made-up-value",
            "  4  STRIPE_WEBHOOK_SECRET=\"made-up-signing-value\"",
            "export GITHUB_TOKEN=made-up-token-value",
            "SLACK_BOT_TOKEN=made.up.value",
            "AWS_SECRET_ACCESS_KEY=madeUpValue/WithSlash+Plus",
            "SECRET_KEY = 'django-made-up-value'",
            // A password that is a word with digits is a value, even beside the key word; an environment file's key holds a
            // value whatever it reads like.
            "password = MyPassword1",
            "DB_PASSWORD=MyPasswordValue",
            // A word with the key word in it but no name's joint is a value, whatever the file.
            "MYSQL_ROOT_PASSWORD: rootpassword",
            "      - POSTGRES_PASSWORD=mypassword",
            "spring.datasource.password=adminpassword",
            "password=secretpassword",
            "DB_PASSWORD=secretpassword",
            "MYSQL_PWD=adminpassword",
            "Server=x;Pwd=mypassword;",
            // Braces only around part of it, or a symbol only at its end: a value, not a template.
            "Server=x;Pwd=pa{ss}word;",
            "password=hunter}",
            // An all-caps key holds a value even when it reads like a name.
            "MYSQL_ROOT_PASSWORD: rootPassword"
        )
    }

    @Test
    fun `strong shapes of secrets are found`() {
        for (text in madeUp()) assertTrue(text, ScreenSecrets.looksSecret(text))
    }

    @Test
    fun `plain code and the word password alone never ask`() {
        val plain = listOf(
            "",
            "Forgot your password?",
            "\$request->validate(['password' => 'required|min:8']);",
            "password: ********",
            "public function index() { return view('orders'); }",
            "sk-short",
            "Route::get('/login', [AuthController::class, 'show']);",
            // A password variable read from the request or another value: code, not a secret.
            "\$password = \$request->input('password');",
            "const password = req.body.password;",
            "password = getenv(\"DB_PASSWORD\")",
            "\$user->password = \$password;",
            "password: null",
            // A type, a parameter or a variable named after it: code.
            "password: string",
            "password: String",
            "login(password=password)",
            "def f(password: str)",
            "fn check(password: Secret)",
            // Code that reads it from elsewhere, also on an environment line.
            "PASSWORD = os.environ[\"DB_PASSWORD\"]",
            "export PGPASSWORD=\$(cat ~/.pgpass)",
            "DB_PASSWORD=\${SECRET}",
            "password: Option<String>",
            "password: SecretString,",
            "password = password",
            // Text in other scripts before the key never trips the reading of it.
            "پاس ورڈ password: string",
            // A variable named after it: code.
            "password: hashedPassword",
            "user.password = newPassword;",
            "\$user->password = \$new_password;",
            "password = passwordHash",
            // An address whose password stands for one kept elsewhere, or with none.
            "DATABASE_URL=postgres://app:\${DB_PASSWORD}@db:5432/shop",
            "postgres://app:\$DB_PASSWORD@db/shop",
            "mongodb://admin:***@cluster0/test",
            "redis://cache:6379/0",
            "https://example.com:8080/login",
            "postgres://%s:%s@%s/%s",
            "amqp://guest:<password>@queue:5672/",
            "url = f\"postgresql://{user}:{password}@{host}/{db}\"",
            // A connection string or a password line that is a template: the value is filled in elsewhere.
            "Server={host};Pwd={password};",
            "conn = f\"Server={host};Database=shop;User Id=sa;Password={db_password};\"",
            "password={password}",
            "  3  DB_PASSWORD={password}",
            "postgres://db?user=app&password={password}&sslmode=require",
            "password=<password>",
            // Secret and token lines with no value, a placeholder, or code reading it.
            "JWT_SECRET=",
            "GITHUB_TOKEN=\${{ secrets.GITHUB_TOKEN }}",
            "API_TOKEN=\$TOKEN",
            "CLIENT_SECRET=***",
            "SECRET_KEY = os.environ[\"SECRET_KEY\"]",
            "API_KEY = os.getenv(\"API_KEY\")",
            "ACCESS_TOKEN = settings.ACCESS_TOKEN",
            "APP_KEY=",
            "MAX_TOKENS=4096",
            "PUSHER_APP_KEY=null"
        )
        for (text in plain) assertFalse(text, ScreenSecrets.looksSecret(text))
    }
}
