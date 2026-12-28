//! The ticket for one captioned call. The server signs it with a private key this relay never has (Ed25519), and the
//! relay checks it with the public ones the server names: whoever gets into the relay can read tickets, and make none.
//!
//! Nothing here falls back to the secret of the live answers, and the address alone decides how a ticket is signed, never
//! the ticket itself.

use std::collections::BTreeSet;
use std::sync::{PoisonError, RwLock};

use base64::Engine;
use base64::engine::general_purpose::URL_SAFE_NO_PAD;
use ring::signature::{ED25519, Ed25519KeyPair, UnparsedPublicKey};
use serde::de::DeserializeOwned;
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::auth::{AuthError, Split, check_times, decode_json, split, valid_id};

/// The `aud` of a ticket for one captioned call. It opens nothing else, and no other token opens a call.
pub const CALL_AUDIENCE: &str = "madad-call";
/// The `aud` and the `role` of the ticket of a web page that follows a call. They count only together, and only for reading.
pub const VIEW_AUDIENCE: &str = "madad-view";
pub const VIEW_ROLE: &str = "viewer";
/// Two keys count at the same time, so that a change of the key cuts no call.
pub const MAX_KEYS: usize = 2;
const MAX_KID_CHARS: usize = 32;
const PUBLIC_BYTES: usize = 32;
/// The key of the finished example in the tests (RFC 8032, section 7.1, test 1). Everybody knows its private half, so it
/// never counts outside of them.
const EXAMPLE_PUBLIC: [u8; PUBLIC_BYTES] = [
    0xd7, 0x5a, 0x98, 0x01, 0x82, 0xb1, 0x0a, 0xb7, 0xd5, 0x4b, 0xfe, 0xd3, 0xc9, 0x64, 0x07, 0x3a,
    0x0e, 0xe1, 0x72, 0xf3, 0xda, 0xa6, 0x23, 0x25, 0xaf, 0x02, 0x1a, 0x68, 0xf7, 0x07, 0x51, 0x1a,
];

/// What a ticket may allow. Each one is named in the ticket on its own.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Right {
    /// A second engine hears every finished line.
    Ear2,
    /// Up to three more tries on the sound of a doubtful fact.
    Again,
    /// The checks against what was agreed before.
    Checks,
    /// The sentence to say.
    Sentences,
    /// A web search for an answer.
    Web,
    /// Reading the deal back, and its card.
    Agreed,
    /// A model translates a line that the live engine did not translate well.
    Translate,
    /// The second engine hears every line of our user too, not only one with a fact, a name or an unsure word. It stands for nothing
    /// without [`Right::Ear2`].
    Ear2Me,
    /// A model translates every finished line, not only a doubtful one. It stands for nothing without [`Right::Translate`]
    /// ([`super::every_line`]).
    EveryLine,
}

impl Right {
    pub const ALL: [Right; 9] = [
        Right::Ear2,
        Right::Again,
        Right::Checks,
        Right::Sentences,
        Right::Web,
        Right::Agreed,
        Right::Translate,
        Right::Ear2Me,
        Right::EveryLine,
    ];

    /// Its name in the ticket.
    pub fn as_str(self) -> &'static str {
        match self {
            Right::Ear2 => "ear2",
            Right::Again => "again",
            Right::Checks => "checks",
            Right::Sentences => "sentences",
            Right::Web => "web",
            Right::Agreed => "agreed",
            Right::Translate => "translate",
            Right::Ear2Me => "ear2_me",
            Right::EveryLine => "every_line",
        }
    }
}

/// The two sums, in US cents, of which the relay takes one: it hears which languages the two sides speak ([`super::money`]).
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
pub struct TranslatorCents {
    pub cents: u64,
    /// When they speak Arabic and Urdu with each other.
    pub ar_ur: u64,
}

/// The claims of a ticket. The person, the workspace, the call and the device belong together: nothing of a call is
/// reached with only some of them. A claim this relay does not know is ignored.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct CallClaims {
    pub iss: String,
    pub aud: String,
    /// The user.
    pub sub: String,
    /// The workspace.
    pub ws: String,
    /// The call: the id every message of it carries as `call`.
    pub sid: String,
    /// The device that records.
    pub dev: String,
    /// The number of this ticket among those of its call, from 1. The highest counts.
    pub n: u64,
    /// What this person may use in this call, by the names of [`Right`]. A missing list, a missing name and a name this
    /// relay does not know are each a no.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub rights: Option<Vec<String>>,
    /// What everything but the captions of this call may cost, in US cents ([`super::money`]). Missing, it is nothing.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub cents: Option<u64>,
    /// What its translator may cost beside that. Missing, what it asks is paid from `cents`.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub translator: Option<TranslatorCents>,
    pub iat: i64,
    pub exp: i64,
    pub jti: String,
    /// Only a ticket of another kind has one.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub role: Option<String>,
    /// The person's file that our user chose for this call, and which of their choices it is. One without the other is none.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub file_id: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub file_v: Option<u64>,
    /// When the server last learned something new for that file, on the clock of the pack's `version`. A pack from before that
    /// is asked for again.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub pack_v: Option<u64>,
    /// The checks that are switched off for this person: read it with [`Self::checks_off`]. A list that nobody can read costs no
    /// call its ticket.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub quiet: Option<Value>,
    /// The checks that this person has only as one of our trial: each of their cards says so. Read it with [`Self::checks_on_trial`].
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub trial: Option<Value>,
    /// What each side speaks, as the app knows it: read it with [`Self::languages`].
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub langs: Option<Value>,
}

/// The claims of a ticket that can only read one call: that of the person who opens its web page. It has no right and no
/// number. Whatever else stands in it is ignored.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct ViewClaims {
    pub iss: String,
    pub aud: String,
    pub sub: String,
    pub ws: String,
    pub sid: String,
    pub iat: i64,
    pub exp: i64,
    pub jti: String,
    pub role: String,
}

impl CallClaims {
    pub fn allows(&self, right: Right) -> bool {
        self.rights
            .as_ref()
            .is_some_and(|names| names.iter().any(|name| name == right.as_str()))
    }

    /// The checks that are switched off for this person, by the numbers of their cards (docs/MADAD_CONTRACT.md, 6.1), each once.
    /// What is no such number is none.
    pub fn checks_off(&self) -> Vec<u8> {
        cards_in(self.quiet.as_ref())
    }

    /// The checks whose cards say that they are only tried, in the same way. One that is off as well shows no card at all.
    pub fn checks_on_trial(&self) -> Vec<u8> {
        cards_in(self.trial.as_ref())
    }

    /// The language of our own side and of the other one. `None`: nobody has said it. Languages that nobody can read cost no call its
    /// ticket.
    pub fn languages(&self) -> [Option<String>; 2] {
        ["me", "them"].map(|side| {
            let said = self.langs.as_ref()?.get(side)?.as_str()?;
            (!matches!(said, "" | "auto")).then(|| said.to_owned())
        })
    }

    /// The person's file that our user chose, and the number of that choice.
    pub fn file(&self) -> Option<(&str, u64)> {
        self.file_id.as_deref().zip(self.file_v)
    }

    /// Whether any right of this ticket works on the sound of the call. Without one the relay takes none.
    pub fn allows_sound(&self) -> bool {
        self.allows(Right::Ear2) || self.allows(Right::Again)
    }

    /// The rights this ticket gives, by name.
    pub fn allowed(&self) -> Vec<&'static str> {
        Right::ALL
            .into_iter()
            .filter(|right| self.allows(*right))
            .map(Right::as_str)
            .collect()
    }

    /// Whether `next` is for the same call of the same person on the same device, and not older than this ticket.
    pub(super) fn admits(&self, next: &CallClaims) -> Result<(), AuthError> {
        if (&self.sub, &self.ws, &self.sid, &self.dev)
            != (&next.sub, &next.ws, &next.sid, &next.dev)
        {
            return Err(AuthError::WrongSession);
        }
        // The server gives each number once.
        if next.n < self.n || (next.n == self.n && next.jti != self.jti) {
            return Err(AuthError::Superseded);
        }
        Ok(())
    }
}

/// The numbers of cards in such a list, each once.
pub(crate) fn cards_in(list: Option<&Value>) -> Vec<u8> {
    let named = list.and_then(Value::as_array).into_iter().flatten();
    let numbers = named.filter_map(|number| u8::try_from(number.as_u64()?).ok());
    let cards: BTreeSet<u8> = numbers.filter(|number| (1..=9).contains(number)).collect();
    cards.into_iter().collect()
}

/// A public key as the server names it: `{"kid": "…", "alg": "EdDSA", "public": "…"}`.
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct PublicKey {
    /// Its name: a short random word.
    pub kid: String,
    pub alg: String,
    /// The 32 bytes of the key, base64url without `=`.
    pub public: String,
}

impl PublicKey {
    fn read(&self) -> Option<Key> {
        let named = !self.kid.is_empty()
            && self.kid.len() <= MAX_KID_CHARS
            && self
                .kid
                .bytes()
                .all(|b| b.is_ascii_alphanumeric() || matches!(b, b'-' | b'_'));
        let public: [u8; PUBLIC_BYTES] =
            URL_SAFE_NO_PAD.decode(&self.public).ok()?.try_into().ok()?;
        let known_to_all = public == EXAMPLE_PUBLIC && !cfg!(test);
        (named && self.alg == "EdDSA" && !known_to_all).then(|| Key {
            kid: self.kid.clone(),
            public,
        })
    }

    pub fn is_valid(&self) -> bool {
        self.read().is_some()
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
struct Key {
    kid: String,
    public: [u8; PUBLIC_BYTES],
}

/// Checks the tickets for captioned calls.
#[derive(Debug)]
pub struct CallVerifier {
    issuer: String,
    keys: RwLock<Vec<Key>>,
}

impl CallVerifier {
    /// Without a key: every ticket is refused until [`CallVerifier::set_keys`].
    pub fn new(issuer: impl Into<String>) -> Self {
        CallVerifier {
            issuer: issuer.into(),
            keys: RwLock::default(),
        }
    }

    /// From now on the first two good keys of `keys` count, and no others. An empty list takes all of them away. A list
    /// in which nothing can be read changes nothing, and is `false`.
    pub fn set_keys(&self, keys: &[PublicKey]) -> bool {
        let mut read: Vec<Key> = Vec::with_capacity(MAX_KEYS);
        for key in keys.iter().filter_map(PublicKey::read) {
            // One name is one key: a second one of that name does not count.
            if read.len() < MAX_KEYS && read.iter().all(|other| other.kid != key.kid) {
                read.push(key);
            }
        }
        if read.is_empty() && !keys.is_empty() {
            return false;
        }
        *self.keys.write().unwrap_or_else(PoisonError::into_inner) = read;
        true
    }

    pub fn count(&self) -> usize {
        self.keys
            .read()
            .unwrap_or_else(PoisonError::into_inner)
            .len()
    }

    /// The claims of `ticket` at unix time `now`, when it is good.
    pub fn verify(&self, ticket: &str, now: i64) -> Result<CallClaims, AuthError> {
        let claims: CallClaims = self.read(ticket, CALL_AUDIENCE)?;
        check_times(claims.iat, claims.exp, now)?;
        let ids = [
            &claims.sub,
            &claims.ws,
            &claims.sid,
            &claims.dev,
            &claims.jti,
        ];
        if !ids.into_iter().all(|id| is_good_id(id)) || claims.n == 0 || claims.role.is_some() {
            return Err(AuthError::Claims);
        }
        Ok(claims)
    }

    /// The claims of a ticket that only reads, when it is good.
    pub fn verify_view(&self, ticket: &str, now: i64) -> Result<ViewClaims, AuthError> {
        let claims: ViewClaims = self.read(ticket, VIEW_AUDIENCE)?;
        check_times(claims.iat, claims.exp, now)?;
        let ids = [&claims.sub, &claims.ws, &claims.sid, &claims.jti];
        if !ids.into_iter().all(|id| is_good_id(id)) || claims.role != VIEW_ROLE {
            return Err(AuthError::Claims);
        }
        Ok(claims)
    }

    /// What stands in a ticket with a good signature, when it is for `audience`.
    fn read<T: DeserializeOwned>(&self, ticket: &str, audience: &str) -> Result<T, AuthError> {
        /// Read first, so that a ticket of another kind is refused for what it is.
        #[derive(Deserialize)]
        struct Kind {
            iss: String,
            aud: String,
        }
        let Split {
            header,
            payload,
            signature,
            signed,
        } = split(ticket)?;
        if header.alg != "EdDSA"
            || header.crit.is_some()
            || header.typ.as_deref().is_some_and(|typ| typ != "JWT")
        {
            return Err(AuthError::Algorithm);
        }
        // The one key of that name, or none: the others are never tried.
        let kid = header.kid.ok_or(AuthError::UnknownKey)?;
        let public = {
            let keys = self.keys.read().unwrap_or_else(PoisonError::into_inner);
            keys.iter()
                .find(|key| key.kid == kid)
                .map(|key| key.public)
                .ok_or(AuthError::UnknownKey)?
        };
        let signature = URL_SAFE_NO_PAD
            .decode(signature)
            .map_err(|_| AuthError::Malformed)?;
        UnparsedPublicKey::new(&ED25519, public)
            .verify(signed.as_bytes(), &signature)
            .map_err(|_| AuthError::Signature)?;

        let kind: Kind = decode_json(payload).map_err(|_| AuthError::Claims)?;
        if kind.iss != self.issuer || kind.aud != audience {
            return Err(AuthError::Audience);
        }
        decode_json(payload).map_err(|_| AuthError::Claims)
    }
}

/// No `/`: an id of a call can then never change a path it stands in.
fn is_good_id(id: &str) -> bool {
    valid_id(id) && !id.contains('/')
}

/// Makes tickets as the server does. The relay itself never makes one: this is for its tests and its load test.
#[allow(
    missing_debug_implementations,
    reason = "it holds a private key, which is never printed"
)]
pub struct CallSigner {
    kid: String,
    pair: Ed25519KeyPair,
}

impl CallSigner {
    /// `None` when `seed` is not 32 bytes.
    pub fn new(kid: impl Into<String>, seed: &[u8]) -> Option<Self> {
        Some(CallSigner {
            kid: kid.into(),
            pair: Ed25519KeyPair::from_seed_unchecked(seed).ok()?,
        })
    }

    pub fn public(&self) -> PublicKey {
        use ring::signature::KeyPair;
        PublicKey {
            kid: self.kid.clone(),
            alg: "EdDSA".to_owned(),
            public: URL_SAFE_NO_PAD.encode(self.pair.public_key()),
        }
    }

    pub fn sign<T: Serialize>(&self, claims: &T) -> String {
        self.sign_with(
            &serde_json::json!({"alg": "EdDSA", "typ": "JWT", "kid": self.kid}),
            claims,
        )
    }

    /// Signs with a header of its own, for tickets that must be refused.
    pub fn sign_with<T: Serialize>(&self, header: &serde_json::Value, claims: &T) -> String {
        let part = |json: Vec<u8>| URL_SAFE_NO_PAD.encode(json);
        let payload = part(serde_json::to_vec(claims).unwrap_or_default());
        let signed = format!(
            "{}.{payload}",
            part(serde_json::to_vec(header).unwrap_or_default())
        );
        format!(
            "{signed}.{}",
            URL_SAFE_NO_PAD.encode(self.pair.sign(signed.as_bytes()))
        )
    }
}

#[cfg(test)]
mod tests {
    use serde_json::{Value, json};

    use super::*;
    use crate::auth::{Claims, TokenSigner, TokenVerifier};
    use crate::config::Secret;

    /// One finished ticket, made by the server's own signing: the same file lies in the server's tests.
    const EXAMPLE: &str = include_str!("../../tests/fixtures/call_ticket.json");
    const NOW: i64 = 1_800_000_060;

    fn signer(name: &str) -> CallSigner {
        CallSigner::new(name, &[name.as_bytes()[0]; 32]).unwrap()
    }

    fn verifier(signers: &[&CallSigner]) -> CallVerifier {
        let verifier = CallVerifier::new("echoledger");
        assert!(
            verifier.set_keys(
                &signers
                    .iter()
                    .map(|signer| signer.public())
                    .collect::<Vec<_>>()
            )
        );
        verifier
    }

    fn claims() -> Value {
        serde_json::from_str::<Value>(EXAMPLE).unwrap()["claims"].clone()
    }

    fn with(name: &str, value: Value) -> Value {
        let mut claims = claims();
        claims[name] = value;
        claims
    }

    fn without(name: &str) -> Value {
        let mut claims = claims();
        assert!(claims.as_object_mut().unwrap().remove(name).is_some());
        claims
    }

    #[test]
    fn the_servers_finished_ticket_is_read_as_it_is_and_the_same_key_makes_the_same_signature() {
        let example: Value = serde_json::from_str(EXAMPLE).unwrap();
        let ticket = example["ticket"].as_str().unwrap();
        let verifier = CallVerifier::new("echoledger");
        let keys: Vec<PublicKey> = serde_json::from_value(example["keys"].clone()).unwrap();
        assert!(verifier.set_keys(&keys));
        let read = verifier
            .verify(ticket, example["now"].as_i64().unwrap())
            .unwrap();
        assert_eq!(
            (
                read.sub.as_str(),
                read.ws.as_str(),
                read.dev.as_str(),
                read.n,
                read.cents
            ),
            ("42", "7", "311", 3, Some(150))
        );
        assert_eq!(
            read.allowed(),
            ["ear2", "again", "checks", "sentences", "web", "agreed"]
        );
        assert_eq!(read.file(), Some(("55", 2)));

        let seed = example["seed_hex"].as_str().unwrap();
        let seed: Vec<u8> = (0..32)
            .map(|at| u8::from_str_radix(&seed[at * 2..at * 2 + 2], 16).unwrap())
            .collect();
        let pair = CallSigner::new("example-1", &seed).unwrap();
        assert_eq!(pair.public(), keys[0]);
        let (signed, signature) = ticket.rsplit_once('.').unwrap();
        assert_eq!(
            URL_SAFE_NO_PAD.encode(pair.pair.sign(signed.as_bytes())),
            signature
        );
    }

    #[test]
    fn only_the_key_of_that_name_counts() {
        let (old, new, wrong) = (signer("old"), signer("new"), signer("wrong"));
        let ticket = old.sign(&claims());
        // During a change both count. When the old one is taken out, its tickets are over.
        let keys = verifier(&[&new, &old]);
        assert!(keys.verify(&ticket, NOW).is_ok());
        assert!(keys.verify(&new.sign(&claims()), NOW).is_ok());
        assert!(keys.set_keys(&[new.public()]));
        assert_eq!(keys.verify(&ticket, NOW), Err(AuthError::UnknownKey));

        assert_eq!(
            keys.verify(&wrong.sign(&claims()), NOW),
            Err(AuthError::UnknownKey)
        );
        // Signed with a wrong key under the name of a good one, and with a good key under a wrong name or none.
        let named = |kid: Value| json!({"alg": "EdDSA", "typ": "JWT", "kid": kid});
        assert_eq!(
            keys.verify(&wrong.sign_with(&named(json!("new")), &claims()), NOW),
            Err(AuthError::Signature)
        );
        for kid in [
            json!("old"),
            json!(""),
            json!("NEW"),
            json!("new "),
            Value::Null,
        ] {
            assert_eq!(
                keys.verify(&new.sign_with(&named(kid.clone()), &claims()), NOW),
                Err(AuthError::UnknownKey),
                "{kid}"
            );
        }
        let nameless = new.sign_with(&json!({"alg": "EdDSA", "typ": "JWT"}), &claims());
        assert_eq!(keys.verify(&nameless, NOW), Err(AuthError::UnknownKey));
    }

    #[test]
    fn the_address_decides_how_a_ticket_is_signed_and_the_ticket_does_not() {
        let good = signer("good");
        let keys = verifier(&[&good]);
        for header in [
            json!({"alg": "none", "kid": "good"}),
            json!({"alg": "HS256", "typ": "JWT", "kid": "good"}),
            json!({"alg": "eddsa", "kid": "good"}),
            json!({"alg": "Ed25519", "kid": "good"}),
            json!({"alg": "EdDSA", "typ": "at+jwt", "kid": "good"}),
            json!({"alg": "EdDSA", "typ": "JWT", "kid": "good", "crit": ["exp"]}),
        ] {
            assert_eq!(
                keys.verify(&good.sign_with(&header, &claims()), NOW),
                Err(AuthError::Algorithm),
                "{header}"
            );
        }
        // The public key is known to everybody. Taken as a secret, it makes no ticket.
        let public = good.public().public;
        for secret in [
            public.clone().into_bytes(),
            URL_SAFE_NO_PAD.decode(&public).unwrap(),
        ] {
            use hmac::{Hmac, KeyInit, Mac};
            let part = |json: Value| URL_SAFE_NO_PAD.encode(json.to_string());
            let signed = format!(
                "{}.{}",
                part(json!({"alg": "HS256", "typ": "JWT", "kid": "good"})),
                part(claims())
            );
            let mut mac = Hmac::<sha2::Sha256>::new_from_slice(&secret).unwrap();
            mac.update(signed.as_bytes());
            let forged = format!(
                "{signed}.{}",
                URL_SAFE_NO_PAD.encode(mac.finalize().into_bytes())
            );
            assert_eq!(keys.verify(&forged, NOW), Err(AuthError::Algorithm));
        }
        let ticket = good.sign(&claims());
        let unsigned = format!("{}.", ticket.rsplit_once('.').unwrap().0);
        assert_eq!(keys.verify(&unsigned, NOW), Err(AuthError::Signature));
        let (signed, signature) = ticket.rsplit_once('.').unwrap();
        let payload = signed.rsplit_once('.').unwrap().1;
        let other = ticket.replacen(
            payload,
            &URL_SAFE_NO_PAD.encode(with("sub", json!("43")).to_string()),
            1,
        );
        assert_eq!(keys.verify(&other, NOW), Err(AuthError::Signature));
        assert_eq!(
            keys.verify(&format!("{signed}.{signature}="), NOW),
            Err(AuthError::Malformed)
        );
    }

    #[test]
    fn a_ticket_of_the_live_answers_opens_no_call_and_a_ticket_of_a_call_no_live_answers() {
        const SECRET: &str = "0123456789abcdefghijklmnopqrstuvwxyz-test-only";
        let good = signer("good");
        let calls = verifier(&[&good]);
        let answers = TokenVerifier::new(vec![Secret::new(SECRET)], "echoledger");
        let live: Claims = serde_json::from_value(json!({
            "iss": "echoledger", "aud": "assist-relay", "sub": "42", "ws": "7", "sid": "s-1", "plan": "pro", "modes": ["fast"],
            "models": [], "budget": {"seconds_left": 60, "cents_left": 10}, "iat": NOW, "exp": NOW + 600, "jti": "j-1"
        }))
        .unwrap();
        let token = TokenSigner::new(Secret::new(SECRET)).sign(&live);
        assert!(answers.verify(&token, NOW).is_ok());
        assert_eq!(calls.verify(&token, NOW), Err(AuthError::Algorithm));
        // The same claims under the new key, and a call's ticket at the address of the live answers.
        assert_eq!(
            calls.verify(&good.sign(&live), NOW),
            Err(AuthError::Audience)
        );
        assert_eq!(
            answers.verify(&good.sign(&claims()), NOW),
            Err(AuthError::Algorithm)
        );
        // The shared secret signs no call, whatever the ticket says.
        let mut call = live;
        call.aud = CALL_AUDIENCE.into();
        let token = TokenSigner::new(Secret::new(SECRET)).sign(&call);
        assert_eq!(
            (calls.verify(&token, NOW), answers.verify(&token, NOW)),
            (Err(AuthError::Algorithm), Err(AuthError::Audience))
        );
    }

    #[test]
    fn a_ticket_says_everything_it_must_and_counts_for_its_time() {
        let good = signer("good");
        let keys = verifier(&[&good]);
        let read = |claims: &Value| keys.verify(&good.sign(claims), NOW).map(|_| ());
        assert_eq!(read(&claims()), Ok(()));
        for name in ["langs", "file_id", "file_v", "cents"] {
            assert_eq!(read(&without(name)), Ok(()), "{name}");
        }
        // The server does not write this one yet, so the finished ticket has none.
        assert_eq!(read(&with("pack_v", json!(7))), Ok(()));
        assert_eq!(read(&with("pack_v", json!(-1))), Err(AuthError::Claims));
        for name in [
            "iss", "aud", "sub", "ws", "sid", "dev", "n", "iat", "exp", "jti",
        ] {
            assert_eq!(read(&without(name)), Err(AuthError::Claims), "{name}");
            assert_eq!(
                read(&with(name, Value::Null)),
                Err(AuthError::Claims),
                "{name}"
            );
        }
        for name in ["sub", "ws", "sid", "dev", "jti"] {
            for bad in ["", "a b", "a\nb", "<b>", "a/b", &"a".repeat(129)] {
                assert_eq!(
                    read(&with(name, json!(bad))),
                    Err(AuthError::Claims),
                    "{name}: {bad:?}"
                );
            }
        }
        assert_eq!(read(&with("n", json!(0))), Err(AuthError::Claims));
        assert_eq!(read(&with("n", json!(-1))), Err(AuthError::Claims));
        assert_eq!(read(&with("role", json!("viewer"))), Err(AuthError::Claims));
        for bad in [json!(-1), json!(0.5), json!("50")] {
            let ticket = with("cents", bad.clone());
            assert_eq!(read(&ticket), Err(AuthError::Claims), "cents: {bad}");
        }
        assert_eq!(
            read(&with("iss", json!("someone"))),
            Err(AuthError::Audience)
        );
        for aud in [
            "madad-view",
            "assist-relay",
            "assist-relay-companion",
            "madad-call ",
            "",
        ] {
            assert_eq!(
                read(&with("aud", json!(aud))),
                Err(AuthError::Audience),
                "{aud}"
            );
        }
        assert_eq!(
            read(&with("aud", json!(["madad-call"]))),
            Err(AuthError::Claims)
        );

        let (ticket, exp) = (good.sign(&claims()), 1_800_000_900);
        assert!(keys.verify(&ticket, exp + 29).is_ok());
        assert_eq!(keys.verify(&ticket, exp + 30), Err(AuthError::Expired));
        assert_eq!(
            keys.verify(&ticket, 1_800_000_000 - 31),
            Err(AuthError::NotYetValid)
        );
        assert_eq!(
            read(&with("exp", json!(1_800_000_901))),
            Err(AuthError::TooLong)
        );
    }

    #[test]
    fn a_list_of_keys_counts_as_it_is_and_a_broken_one_changes_nothing() {
        let (a, b, c) = (signer("a"), signer("b"), signer("c"));
        let keys = CallVerifier::new("echoledger");
        assert_eq!(
            (keys.count(), keys.verify(&a.sign(&claims()), NOW)),
            (0, Err(AuthError::UnknownKey))
        );
        // The newest two.
        assert!(keys.set_keys(&[a.public(), b.public(), c.public()]));
        assert_eq!(keys.count(), 2);
        assert_eq!(
            keys.verify(&c.sign(&claims()), NOW),
            Err(AuthError::UnknownKey)
        );

        let short = PublicKey {
            public: URL_SAFE_NO_PAD.encode([1; 31]),
            ..a.public()
        };
        let other = PublicKey {
            alg: "RS256".into(),
            ..a.public()
        };
        let odd = PublicKey {
            kid: "../a".into(),
            ..a.public()
        };
        let nameless = PublicKey {
            kid: String::new(),
            ..a.public()
        };
        for broken in [&short, &other, &odd, &nameless] {
            assert!(!broken.is_valid());
            assert!(!keys.set_keys(std::slice::from_ref(broken)), "{broken:?}");
        }
        assert!(
            keys.verify(&a.sign(&claims()), NOW).is_ok(),
            "the keys from before still count"
        );
        // Good ones beside broken ones count, and a name only once.
        let twin = PublicKey {
            kid: "c".into(),
            ..a.public()
        };
        assert!(keys.set_keys(&[short, c.public(), twin]));
        assert_eq!(keys.count(), 1);
        assert!(keys.verify(&c.sign(&claims()), NOW).is_ok());
        // The server has none any more.
        assert!(keys.set_keys(&[]));
        assert_eq!(
            (keys.count(), keys.verify(&c.sign(&claims()), NOW)),
            (0, Err(AuthError::UnknownKey))
        );
    }

    #[test]
    fn a_right_counts_only_by_its_exact_name() {
        for right in Right::ALL {
            let only: CallClaims =
                serde_json::from_value(with("rights", json!([right.as_str()]))).unwrap();
            assert_eq!(only.allowed(), [right.as_str()]);
            assert_eq!(
                only.allows_sound(),
                matches!(right, Right::Ear2 | Right::Again)
            );
        }
        for none in [
            without("rights"),
            with("rights", json!([])),
            with(
                "rights",
                json!(["EAR2", "ear2 ", "*", "all", "listen_again"]),
            ),
        ] {
            let none: CallClaims = serde_json::from_value(none).unwrap();
            assert_eq!((none.allowed().len(), none.allows_sound()), (0, false));
        }
    }

    /// A list that this relay cannot read must cost nobody the call.
    #[test]
    fn the_checks_that_are_off_and_those_on_trial_are_the_numbers_of_cards_and_nothing_else_in_a_list_counts() {
        for (list, cards) in [
            (None, vec![]),
            (Some(json!([4])), vec![4]),
            (Some(json!([9, 1, 1, 7])), vec![1, 7, 9]),
            (Some(json!([0, 10, 99, 256, 257, -1, 2.5, "3", null, [5], 6])), vec![6]),
            (Some(json!([])), vec![]),
            (Some(json!(null)), vec![]),
            (Some(json!("4")), vec![]),
            (Some(json!({"4": true})), vec![]),
        ] {
            let with = |name: &str| -> CallClaims {
                let mut ticket = claims();
                if let Some(list) = &list {
                    ticket[name] = list.clone();
                }
                serde_json::from_value(ticket).expect("still a ticket")
            };
            let (off, tried) = (with("quiet"), with("trial"));
            assert_eq!((off.checks_off(), off.checks_on_trial()), (cards.clone(), vec![]), "{list:?}");
            assert_eq!((tried.checks_off(), tried.checks_on_trial()), (vec![], cards), "{list:?}");
        }
    }

    #[test]
    fn the_languages_of_a_ticket_that_nobody_can_read_cost_no_call_its_ticket() {
        let said = |me: Option<&str>, them: Option<&str>| [me, them].map(|lang| lang.map(str::to_owned));
        for (langs, says) in [
            (None, said(None, None)),
            (Some(json!({"me": "ur", "them": "ar-AE"})), said(Some("ur"), Some("ar-AE"))),
            // One that nobody has said is not in the ticket.
            (Some(json!({"them": "ar"})), said(None, Some("ar"))),
            (Some(json!({"me": null, "them": "ur-Latn"})), said(None, Some("ur-Latn"))),
            (Some(json!({"me": "auto", "them": ""})), said(None, None)),
            (Some(json!({"me": 7, "them": ["ar"], "us": "en"})), said(None, None)),
            (Some(json!(null)), said(None, None)),
            (Some(json!("ar")), said(None, None)),
            (Some(json!([])), said(None, None)),
        ] {
            let mut ticket = claims();
            ticket.as_object_mut().unwrap().remove("langs");
            if let Some(langs) = &langs {
                ticket["langs"] = langs.clone();
            }
            let read: CallClaims = serde_json::from_value(ticket).expect("still a ticket");
            assert_eq!(read.languages(), says, "{langs:?}");
        }
    }

    #[test]
    fn the_highest_number_counts_for_the_same_person_workspace_call_and_device() {
        let claims = |change: Value| -> CallClaims {
            let mut claims = claims();
            for (name, value) in change.as_object().unwrap() {
                claims[name] = value.clone();
            }
            serde_json::from_value(claims).unwrap()
        };
        let now = claims(json!({}));
        assert_eq!(now.admits(&now), Ok(()), "the same ticket after a break");
        assert_eq!(now.admits(&claims(json!({"n": 4, "jti": "next"}))), Ok(()));
        assert_eq!(
            now.admits(&claims(json!({"n": 2, "jti": "before"}))),
            Err(AuthError::Superseded)
        );
        assert_eq!(
            now.admits(&claims(json!({"jti": "twin"}))),
            Err(AuthError::Superseded)
        );
        for name in ["sub", "ws", "sid", "dev"] {
            assert_eq!(
                now.admits(&claims(json!({name: "other", "n": 9}))),
                Err(AuthError::WrongSession),
                "{name}"
            );
        }
    }
}
