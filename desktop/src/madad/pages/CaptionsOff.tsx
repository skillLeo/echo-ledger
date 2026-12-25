// Where the lines stand, while our user has switched the captions off: an empty middle would look broken.
import { word, type WindowLang } from "../words";
import { Act } from "./Act";

/** `onOn` null: they cannot be switched on from here now, and the button says so. */
export function CaptionsOff({ lang, onOn }: { lang: WindowLang; onOn: (() => void) | null }) {
  return (
    <div className="mdp">
      <div className="mdp-empty"><p role="status">{word("window.captionsOff", lang)}</p><Act look="outlined" icon="captions" reason={onOn ? null : word("after.notYet", lang)} onPress={() => onOn?.()}>{word("window.captionsOn", lang)}</Act></div>
    </div>
  );
}
