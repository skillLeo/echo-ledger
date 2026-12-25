"""Lining up two readings of the same sound word by word, for the bench only: what stands opposite a fact, where a lost "not" belongs,
and which part of a longer clip is the line itself. The product has its own code for this; the bench must not borrow it."""
from __future__ import annotations

from difflib import SequenceMatcher

from common import key_facts
from key_facts import Fact, Token, compare_facts, fold, same, tokens


def like(a: str, b: str) -> float:
    return 1.0 if a == b else SequenceMatcher(None, a, b, autojunk=False).ratio()


def align(A: list[Token], B: list[Token]) -> list[tuple[int | None, int | None]]:
    """Pairs of word places, in order. Words that sound or look alike pair more cheaply than strangers; a word alone costs 0.75."""
    n, m = len(A), len(B)
    cost = [[0.0] * (m + 1) for _ in range(n + 1)]
    for i in range(n - 1, -1, -1):
        cost[i][m] = 0.75 * (n - i)
    for j in range(m - 1, -1, -1):
        cost[n][j] = 0.75 * (m - j)
    swap = [[0.0 if a.word == b.word else 1.2 - 0.7 * like(a.word, b.word) for b in B] for a in A]
    for i in range(n - 1, -1, -1):
        for j in range(m - 1, -1, -1):
            cost[i][j] = min(cost[i + 1][j + 1] + swap[i][j], cost[i + 1][j] + 0.75, cost[i][j + 1] + 0.75)
    out, i, j = [], 0, 0
    while i < n or j < m:
        if i < n and j < m and abs(cost[i][j] - cost[i + 1][j + 1] - swap[i][j]) < 1e-9:
            out.append((i, j)); i, j = i + 1, j + 1
        elif i < n and abs(cost[i][j] - cost[i + 1][j] - 0.75) < 1e-9:
            out.append((i, None)); i += 1
        else:
            out.append((None, j)); j += 1
    return out


def touched(T: list[Token], a: int, b: int) -> list[int]:
    return [i for i, t in enumerate(T) if t.start < b and a < t.end]


def change(text: str, here: Fact | None, other: str, there: Fact | None, lang: str) -> tuple[tuple[int, int], tuple[int, int, str]]:
    """(place, edit): the words of `text` that a doubt is about, and what must be done to `text` so that it says what `other` says.
    here is None for something only the other ear heard: the place is the word it would change ("can" for "can't")."""
    if here and there:
        return (here.start, here.end), (here.start, here.end, other[there.start:there.end])
    A, B = tokens(text, lang), tokens(other, lang)
    pairs = align(A, B)
    if here:                                                        # the other ear heard nothing of it
        mine = set(touched(A, here.start, here.end))
        js = [j for i, j in pairs if i in mine and j is not None]
        if js:
            return (here.start, here.end), (here.start, here.end, other[B[js[0]].start:B[js[-1]].end])
        i = max(mine)
        if i + 1 < len(A):
            return (here.start, here.end), (here.start, A[i + 1].start, "")
        first = min(mine)
        return (here.start, here.end), (A[first - 1].end if first else 0, here.end, "")
    his = set(touched(B, there.start, there.end))
    mine = [i for i, j in pairs if j in his and i is not None]
    words = other[there.start:there.end]
    if mine:
        a, b = A[mine[0]].start, A[mine[-1]].end
        return (a, b), (a, b, words)
    after = [i for i, j in pairs if j is not None and j > max(his) and i is not None]
    if after:
        t = A[after[0]]
        return (t.start, t.end), (t.start, t.start, words + " ")
    t = A[-1]
    return (t.start, t.end), (t.end, t.end, " " + words)


def only_the_line(longer: str, lines: list[str], lang: str) -> str:
    """The longer clip also holds the end of the sentence before and the start of the one after. Keeps the words that belong to the line,
    measured against what the ears wrote for the line alone: the neighbour's price must never vote."""
    C, best = tokens(longer, lang), (0, None)
    for text in lines:
        A = tokens(text, lang)
        good = [(i, j) for i, j in align(A, C) if i is not None and j is not None and like(A[i].word, C[j].word) >= 0.75]
        if len(good) > best[0]:
            first, last = max(0, good[0][1] - good[0][0]), min(len(C) - 1, good[-1][1] + len(A) - 1 - good[-1][0])
            best = (len(good), (first, last))
    if best[1] is None:
        return longer
    return longer[C[best[1][0]].start:C[best[1][1]].end]


def value_at(known: Fact, base: list[Fact], heard: list[Fact]) -> Fact | None:
    """What another reading says where the base reading says `known`. `known` itself when it says the same."""
    for d in compare_facts(base, heard):
        if d.first is known:
            return d.second
    return known


def pair_up(A: list[Fact], B: list[Fact]) -> list[tuple[Fact, Fact]]:
    """Facts that both ears heard, in order (after compare_facts found no doubt, or for those outside the doubts)."""
    out, start = [], 0
    for a in A:
        for j in range(start, len(B)):
            if same(a, B[j]):
                out.append((a, B[j]))
                start = j + 1
                break
    return out


def word_at(text: str, a: int, b: int, other: str, lang: str) -> str:
    """The words of `other` that stand opposite text[a:b]."""
    A, B = tokens(text, lang), tokens(other, lang)
    mine = set(touched(A, a, b))
    js = [j for i, j in align(A, B) if i in mine and j is not None]
    return other[B[js[0]].start:B[js[-1]].end] if js else ""


__all__ = ["change", "only_the_line", "value_at", "pair_up", "word_at", "like", "fold", "key_facts"]
