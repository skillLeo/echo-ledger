// Practice's one way in: "Practice first", "Practice this" and the Practice choice's Start on the Assistant page, and
// the practice card's "Practice these 2 again", all come here, and only here. The beginner practice (V23-23) asks the
// relay's questions in its own order, from one prepared question on ("Practice this"), only chosen questions ("Practice
// these again"), and in a client meeting rehearses the opening first. No call is recorded.
import { markFirstDay } from "../home/firstDay";
import { assist, type AssistStarted, type PracticeQuestionSpec } from "../assist/adapter";

export type PracticeRequest = {
  /** The prep whose questions are practised; none: a practice with no prep. */
  prepId: string | null;
  /** "Practice this": the prepared question to start with (its place in Get ready's list); none: from the start. */
  question?: number | null;
  /** A client meeting's practice starts with the opening. */
  opening?: boolean;
  /** "Practice these again": these questions only, in order. */
  questions?: PracticeQuestionSpec[] | null;
  /** The practice card's own session, still running: it ends as this one starts. */
  replacing?: string | null;
};

export async function startPractice(request: PracticeRequest): Promise<AssistStarted> {
  // What this practice asks goes to the core just before its start, which takes it (a start that isn't a practice
  // drops it).
  await assist.practicePlan({
    questions: request.questions?.length ? request.questions : null,
    from: request.question ?? null,
    opening: request.opening === true,
  });
  const started = request.replacing
    ? await assist.startReplacing(request.replacing, request.prepId, null, true, null)
    : await assist.start(request.prepId, null, null, true);
  markFirstDay("practice");
  return started;
}
