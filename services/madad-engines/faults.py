# Plants one fault at a time and says which tests see it. For one run on GitHub, not for merging.
import subprocess, sys, signal, re, time
CRATE="."
A,B,P,J="src/again/mod.rs","src/again/ballot.rs","src/again/place.rs","src/judge.rs"
L="src/again/limit.rs"
F=[
 ("nothing changed",A,'const NAMES: usize = 100;','const NAMES: usize = 100;'),
 ("a late answer is heard",A,'Event::Reply(at, reply) if now <= end =>','Event::Reply(at, reply) if now <= end || true =>'),
 ("a unit only one heard stays",B,'        fact.unit = None;\n',''),
 ("a month only one heard stays",B,'self.facts.iter().min_by_key(|fact| days(fact))','self.facts.iter().max_by_key(|fact| days(fact))'),
 ("the money is looked at first and added later",L,"""            let mut used = self.used();
            used.micro_usd = used.micro_usd.checked_add(price).filter(|sum| *sum <= self.0.highest.micro_usd)?;""","""            self.micro_usd().checked_add(price).filter(|sum| *sum <= self.0.highest.micro_usd)?;
            self.used().micro_usd += price;"""),
 ("what one call gave back is not back for all",L,'around.settle(micro_usd);','around.settle(micro_usd.max(1));'),
 ("a second number in the line is no matter",P,'if is_counted(fact) && lined.doubts','if false && is_counted(fact) && lined.doubts'),
 ("the line's own second number takes the vote away",P,'.any(|doubt| doubt.first.is_none() && doubt.second.as_ref().is_some_and(is_counted))','.any(|doubt| doubt.second.as_ref().is_some_and(is_counted)) || lined.second.iter().filter(|fact| is_counted(fact)).count() > 1'),
 ("yes and no together are the first of them",P,'if (says("yes") && (says("no") || fact.kind == "not")) || (says(UNCLEAR) && !says("yes")) {','if says(UNCLEAR) && !says("yes") {'),
 ("an answer with a no in it that is no no is a vote",P,'if (says("yes") && (says("no") || fact.kind == "not")) || (says(UNCLEAR) && !says("yes")) {','if says("yes") && (says("no") || fact.kind == "not") {'),
 ("no problem is a no",P,'let longer = || (2..=ANSWER_WORDS).rev();','let longer = || (9..=ANSWER_WORDS).rev();'),
 ("another word for yes is no yes",P,'let is_other = near < TOO_DIFFERENT;','if near < TOO_DIFFERENT { return Err(NoVote::Elsewhere); }\n                let is_other = false;'),
 ("a word nobody can read is nothing",P,'.filter(|(_, there)| there.is_empty() || fact.kind == "not")',''),
 ("a number among other words corrects a number alone",P,'(is_alone(all, &fact) && place','(place'),
 ("a line of words is corrected by a number alone",P,'&& is_alone(&tokens(&ear.text, lang), own)',''),
 ("two against one take a not away",P,'matches!(fact.kind.as_str(), "name" | "not" | "yesno") ||',''),
 ("the judge is a second voice of an engine",A,'able().find(|judge| !self.ballot.has(judge.info().family))','able().next()'),
 ("a judge is not asked when its engine was down",A,'.or_else(|| able().find(|judge| !self.ballot.has(judge.info().family)))',''),
]
missed=[]
for n,(why,file,old,new) in enumerate(F):
    p=f"{CRATE}/{file}"
    good=open(p,encoding="utf8").read()
    def back(*got):
        open(p,"w",encoding="utf8").write(good)
        if got: sys.exit(143)
    for s in (signal.SIGTERM,signal.SIGINT,signal.SIGHUP): signal.signal(s,back)
    try:
        assert good.count(old)==1,(why,good.count(old))
        open(p,"w",encoding="utf8").write(good.replace(old,new))
        t=time.time()
        r=subprocess.run(["cargo","test","--locked","--no-fail-fast","--lib","--test","again","--test","judge"],cwd=CRATE,capture_output=True,text=True,timeout=600)
        out=r.stdout+r.stderr
        failed=sorted(set(re.findall(r"^test (\S+) \.\.\. FAILED",out,re.M)))
        built="could not compile" not in out
        if (r.returncode==0)!=(n==0) or not built: missed.append(why)
        print(f"{n} {'RED' if r.returncode else 'GREEN!'} | {why} | built={built} | {time.time()-t:.0f}s | {', '.join(failed)}",flush=True)
        if not built: print(out[-1500:])
    finally:
        back()
print("not as planned:",missed)
sys.exit(1 if missed else 0)
