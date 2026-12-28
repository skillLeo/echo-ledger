// Whether a person is a man or a woman: our user says it, nobody guesses it, and "not said" is where it starts. Arabic and Urdu
// have other words for each, so a line of the call can be translated right. A company has one choice for each of its people.
import { Icon, Icons, Menu } from "../components";
import { usePlace } from "./context";
import type { Form, Spoken } from "./data";
import type { WordKey } from "./words";

const FORM_WORD: Record<Form, WordKey> = { him: "form.him", her: "form.her" };
const FORMS = ["him", "her"] as const satisfies readonly Form[];

export function ManOrWoman({ people, setForm }: { people: readonly Spoken[]; setForm: (name: string, form: Form | null) => void }) {
  const { w } = usePlace().words;
  if (people.length === 0) return null;
  const alone = people.length === 1;
  return (
    <div className="el-people-where el-people-forms">
      <Icon icon={Icons.UserIcon} />
      {!alone && <span className="el-secondary">{w("formOfThem")}</span>}
      {people.map(({ name, form }) => {
        const ask = w("formAsk", { name });
        const is = w(form ? FORM_WORD[form] : "form.none");
        return (
          <Menu key={name} label={ask} align="start" button={{ size: "sm", variant: form ? "quiet" : undefined, iconEnd: Icons.ChevronDownIcon, text: alone && !form ? ask : <><bdi>{name}</bdi>: {is}</>, "aria-label": `${ask} ${is}` }}
            items={[...FORMS.map((one) => ({ label: w(FORM_WORD[one]), radio: true, checked: form === one, onPick: () => setForm(name, one) })), { label: w("form.none"), radio: true, checked: form === null, separator: true, onPick: () => setForm(name, null) }]} />
        );
      })}
      {people.some(({ form }) => form === null) && <span className="el-caption">{w("formWhy")}</span>}
    </div>
  );
}
