// Earlier calls on the Teach page: the offer with its price, how far the reading is, and "Which one is you?" for a
// recording where both voices came from one microphone (plan 30, points 3 and 7; docs/MADAD_API.md, MM-15c).
import { Button, Icon, Icons, Progress } from "../components";
import { useWords } from "./context";
import { usd, type OldCalls, type OldCallsNow, type WhichVoice } from "./useOldCalls";
import { Said, useOnce } from "./parts";
import { dayFull } from "./when";

/** What nobody read yet and what it costs; while it is read, how far it is. The sum on the button is the one agreed to. */
export function OldCallsOffer({ now, failed }: { now: OldCallsNow; failed: (e: unknown) => void }) {
  const { w } = useWords();
  const { calls, followed } = now;
  if (!calls) return null;
  // The last one of a yes is read and no longer waits: it can be followed to its end, but not stopped.
  const going = calls.asked || (followed && calls.waiting > 0 && calls.price.calls === 0);
  if (!going && calls.price.calls === 0 && calls.failed.length === 0 && !followed) return null;
  return (
    <section className="el-people-old" aria-label={w("old.title")}>
      {going ? <Going now={now} calls={calls} failed={failed} /> : calls.price.calls > 0 ? <Offer now={now} calls={calls} failed={failed} /> : <Done calls={calls} />}
      <Rest calls={calls} />
    </section>
  );
}

type Part = { now: OldCallsNow; calls: OldCalls; failed: (e: unknown) => void };

function Going({ now, calls, failed }: Part) {
  const { w } = useWords();
  const [busy, once] = useOnce();
  const far = w("old.far", { done: calls.done, waiting: calls.waiting });
  const held = calls.off ? w(`why.${calls.off}`) : calls.waitsFor ? w(`old.waits.${calls.waitsFor}`) : null;
  return (
    <>
      <p className="el-people-old__title"><Icon icon={Icons.PendingIcon} size="md" /><b>{w("old.going")}</b></p>
      <Progress value={calls.done} max={calls.done + calls.waiting} label={w("old.going")} valueText={far} />
      <div className="el-people-old__foot">
        <span className="el-caption" role="status">{far}</span>
        {calls.asked && <Button aria-busy={busy || undefined} onClick={() => once(() => now.stop().catch(failed))}>{w("old.stop")}</Button>}
      </div>
      <p className="el-caption" data-tone={held ? "warn" : undefined}>{held ?? w("old.leave")}</p>
    </>
  );
}

function Offer({ now, calls: { price, offer, creditsLeft, off }, failed }: Part) {
  const { w, n, dots } = useWords();
  const [busy, once] = useOnce();
  const left = { left: usd(creditsLeft) };
  return (
    <>
      <p className="el-people-old__title"><Icon icon={Icons.PhoneIcon} size="md" /><b>{n("oldCalls", price.calls)}</b></p>
      <p className="el-secondary">{w("old.about")}</p>
      {now.note && <p data-tone={now.note === "dearer" ? "warn" : undefined} role="status">{w(`old.${now.note}`)}</p>}
      <div className="el-people-old__foot">
        <span className="el-caption">{dots(n("minutes", price.minutes), usd(price.usd))}</span>
        {offer && (
          <Button className="el-people-soft" aria-busy={busy || undefined} onClick={() => once(() => now.read().catch(failed))}>
            {w("old.read", { calls: n("calls", offer.calls), price: usd(offer.usd) })}
          </Button>
        )}
      </div>
      {offer ? <p className="el-caption">{offer.calls < price.calls && <>{w("old.newest")} </>}{w("old.credits", left)}</p>
        : <p className="el-caption" data-tone="warn">{off ? w(`why.${off}`) : w("old.tooLittle", left)}</p>}
    </>
  );
}

function Done({ calls }: { calls: OldCalls }) {
  const { n } = useWords();
  if (calls.done === 0) return null;
  return <p className="el-people-old__title" data-tone="good" role="status"><Icon icon={Icons.BothAgreedIcon} size="md" /><b>{n("oldRead", calls.done)}</b></p>;
}

/** What was not read, and why. */
function Rest({ calls }: { calls: OldCalls }) {
  const { n } = useWords();
  return (
    <>
      {calls.failed.map((f) => <p key={f.why} className="el-caption" data-failed={f.why}>{n(`oldFailed.${f.why}`, f.calls)}</p>)}
      {calls.leftOut > 0 && calls.price.calls > 0 && <p className="el-caption">{n("oldLeftOut", calls.leftOut)}</p>}
    </>
  );
}

/** One recording at a time. What was said in it counts for nothing before the answer, and "Not sure" is an answer. One that is
 *  read again for the answer costs money: the sum stands on what is pressed, and "Not sure" reads nothing. */
export function WhichOneIsYou({ ask, onAnswer }: { ask: WhichVoice; onAnswer: (voice: string | null) => Promise<void> }) {
  const { w, lang } = useWords();
  const [busy, once] = useOnce();
  return (
    <div className="el-people-choice" role="group" aria-labelledby="el-people-which-title" aria-describedby="el-people-which-about">
      <p id="el-people-which-title" className="el-people-choice__title"><Icon icon={Icons.MicIcon} />{w("which")}</p>
      <p className="el-caption"><bdi>{ask.name}</bdi>{ask.at && <> · {dayFull(ask.at, lang)}</>}</p>
      {ask.voices.map((voice) => (
        <button key={voice.id} type="button" className="el-people-choice__one el-people-which__one" aria-busy={busy || undefined} onClick={() => once(() => onAnswer(voice.id))}>
          <span className="el-people-which__me">{ask.usd > 0 ? w("whichMePaid", { price: usd(ask.usd) }) : w("whichMe")}</span>
          {voice.lines.map((line, i) => <Said key={i} text={`“${line.text}”`} lang={line.lang} />)}
        </button>
      ))}
      <p id="el-people-which-about" className="el-caption">{w("whichAbout")}{ask.usd > 0 && <> {w("whichAgain")}</>}</p>
      <Button variant="quiet" aria-busy={busy || undefined} onClick={() => once(() => onAnswer(null))}>{w("whichNot")}</Button>
    </div>
  );
}
