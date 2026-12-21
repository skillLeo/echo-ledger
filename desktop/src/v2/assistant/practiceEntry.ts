// Practice's one way in: "Practice first", "Practice this", the Practice choice's Start and "End it and start this
// one" after another session ran on the Assistant page, and the practice card's "Practice these 2 again", all come
// here, and only here. The question asked for (or a client meeting's opening, or the chosen questions) goes to the
// core, which tells the relay where the practice starts and what it asks. No call is recorded.
import { markFirstDay } from "../home/firstDay";
import { assist, type AssistStarted, type PracticeQuestionSpec } from "../assist/adapter";
import type { PracticeFrom } from "../../lib/ipc";

export type PracticeRequest = {
  /** The prep whose questions are practised; none: a practice with no prep. */
  prepId: string | null;
  /** "Practice this": the prepared question to start with (its place in Get ready's list); none: from the start. */
  question?: number | null;
  /** A client meeting's practice starts with the opening. */
  opening?: boolean;
  /** "Practice these again": these questions only, in order. */
  questions?: PracticeQuestionSpec[] | null;
};

/** Where the request says the practice starts (pure): none from the beginning. */
export function practiceFrom(request: PracticeRequest): PracticeFrom | null {
  if (request.questions?.length) return { questions: request.questions };
  if (typeof request.question === "number" && request.question >= 0) return { question: request.question };
  return request.opening ? { opening: true } : null;
}

export async function startPractice(request: PracticeRequest): Promise<AssistStarted> {
  const started = await assist.start(request.prepId, null, null, true, practiceFrom(request));
  markFirstDay("practice");
  return started;
}

/** The same practice after the person ended the session that ran (409 session_active's "End it and start this one"). */
export async function replacePractice(runningSessionId: string | null, request: PracticeRequest): Promise<AssistStarted> {
  const started = await assist.startReplacing(runningSessionId, request.prepId, null, true, null, practiceFrom(request));
  markFirstDay("practice");
  return started;
}
