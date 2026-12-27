// One page of a paper (a PDF), as it looks: what "Open" beside a proof of a paper leads to. The picture is made for this look
// only. It is held while the window is open and kept nowhere.
import { useCallback, useEffect, useRef, useState } from "react";
import { Button, Dialog } from "../components";
import { useWords } from "./context";
import { whyOf, type PeopleError } from "./data";
import { Failed, Waiting } from "./parts";

export function PaperPage({ name, page, load, onFiles, onClose }: {
  name: string; page: number; load: () => Promise<string>;
  /** The project's files, where the whole paper is. */
  onFiles?: () => void;
  onClose: () => void;
}) {
  const { w, dots } = useWords();
  const [picture, setPicture] = useState<string | null>(null);
  const [why, setWhy] = useState<PeopleError["why"] | null>(null);
  const asked = useRef(load);
  const turn = useRef(0);
  const look = useCallback(async () => {
    const mine = ++turn.current;
    setWhy(null);
    try {
      const got = await asked.current();
      if (turn.current === mine) setPicture(got);
    } catch (e) {
      if (turn.current === mine) setWhy(whyOf(e));
    }
  }, []);
  useEffect(() => {
    void look();
    return () => { turn.current++; };
  }, [look]);

  const title = dots(name, w("page", { n: page }));
  const files = onFiles && <Button onClick={onFiles}>{w("allFiles")}</Button>;
  return (
    <Dialog open wide title={title} onClose={onClose} closeLabel={w("close")} actions={why ? undefined : files}>
      {why ? <Failed why={why} onAgain={() => void look()} menu={files} /> : picture ? <img className="el-people-paper" src={picture} alt={title} /> : <Waiting cards={1} rows />}
    </Dialog>
  );
}
