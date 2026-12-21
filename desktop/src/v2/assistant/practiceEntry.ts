// Practice's one way in from the Assistant page: "Practice first", "Practice this" and the Practice choice's Start all
// come here, and only here. Beginner practice (V23-23) puts its own start behind this function; until then it starts
// today's practice on the prep (no call is recorded).
import { markFirstDay } from "../home/firstDay";
import { assist, type AssistStarted } from "../assist/adapter";

export type PracticeRequest = {
  /** The prep whose questions are practised; none: a practice with no prep. */
  prepId: string | null;
  /** "Practice this": the prepared question to start with (its place in Get ready's list); none: from the start. */
  question?: number | null;
  /** A client meeting's practice starts with the opening. */
  opening?: boolean;
};

export async function startPractice(request: PracticeRequest): Promise<AssistStarted> {
  const started = await assist.start(request.prepId, null, null, true);
  markFirstDay("practice");
  return started;
}
