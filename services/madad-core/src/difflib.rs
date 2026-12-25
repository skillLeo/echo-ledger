//! Python's `difflib.SequenceMatcher`, ported exactly for `isjunk=None` and `autojunk=False` (CPython `Lib/difflib.py`):
//! `__chain_b`, `find_longest_match` with its extension loops, `get_matching_blocks` with its queue and the merge of
//! adjacent blocks, `get_opcodes` and `ratio`. Generic over the elements: the characters of a word or the words of a
//! line. `tests/difflib_vectors.rs` checks the opcodes, the blocks and the exact ratio against Python.
//!
//! With no junk function and no auto-junk nothing is junk and nothing is popular, so `b2j` holds every position of every
//! element of `b`, and the extension loops of `find_longest_match` never find anything to add (they are kept, as in
//! Python). `b2j` is stored flat and `j2len` as two arrays instead of dicts; the positions are visited in the same order,
//! so every tie is broken the same way.

use std::cell::OnceCell;
use std::collections::HashMap;
use std::hash::Hash;

/// One matching block, `a[a..a + size] == b[b..b + size]` (Python's `Match(a, b, size)`). Ordered like the tuple.
#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord, Hash)]
pub struct Match {
    pub a: usize,
    pub b: usize,
    pub size: usize,
}

/// `(tag, i1, i2, j1, j2)`: tag is "replace", "delete", "insert" or "equal".
pub type Opcode = (&'static str, usize, usize, usize, usize);

/// `a[i]` is not in `b`.
const NOT_IN_B: usize = usize::MAX;

/// Up to this length of `b` the elements are told apart by comparing, above it by hashing. Same ids either way.
const SMALL: usize = 32;

/// Python's `SequenceMatcher(None, a, b, autojunk=False)`.
pub struct SequenceMatcher<'s, T> {
    a: &'s [T],
    b: &'s [T],
    /// `b2j` flattened: the positions in `b` of element `e` are `b2j[b2j_at[e]..b2j_at[e + 1]]`, ascending.
    b2j_at: Vec<usize>,
    b2j: Vec<usize>,
    /// The element of each `a[i]` in `b2j`, or [`NOT_IN_B`] (Python: `b2j.get(a[i], nothing)`).
    a_in_b: Vec<usize>,
    matching_blocks: OnceCell<Vec<Match>>,
    opcodes: OnceCell<Vec<Opcode>>,
}

/// Python's `j2len` and `newj2len`: `len[j + 1]` = length of the longest match ending with `a[i - 1]` and `b[j]`, so
/// `j - 1 = -1` reads 0. `set` lists the entries in use, so the arrays go back to all zeros cheaply.
struct Lengths {
    j2len: Vec<usize>,
    newj2len: Vec<usize>,
    set: Vec<usize>,
    newset: Vec<usize>,
}

impl Lengths {
    fn new(lb: usize) -> Self {
        Lengths { j2len: vec![0; lb + 1], newj2len: vec![0; lb + 1], set: Vec::new(), newset: Vec::new() }
    }

    /// `j2len = newj2len` (and a fresh, empty `newj2len`).
    fn next_row(&mut self) {
        for &k in &self.set {
            self.j2len[k] = 0;
        }
        self.set.clear();
        std::mem::swap(&mut self.j2len, &mut self.newj2len);
        std::mem::swap(&mut self.set, &mut self.newset);
    }

    /// All zeros again after a call (`newj2len` already is after `next_row`).
    fn clear(&mut self) {
        self.next_row();
    }
}

fn calculate_ratio(matches: usize, length: usize) -> f64 {
    if length > 0 { 2.0 * matches as f64 / length as f64 } else { 1.0 }
}

impl<'s, T: Eq + Hash + Clone> SequenceMatcher<'s, T> {
    /// `SequenceMatcher(None, a, b, autojunk=False)`: reads `b` once (`__chain_b`).
    pub fn new(a: &'s [T], b: &'s [T]) -> Self {
        // __chain_b: b2j[elt] = every index of elt in b, ascending. isjunk=None: no junk; autojunk=False: no popular.
        let mut elem_of_b = Vec::with_capacity(b.len());
        let mut a_in_b = Vec::with_capacity(a.len());
        let distinct = if b.len() <= SMALL {
            let mut firsts: Vec<usize> = Vec::new(); // where each distinct element of b first appears
            for (j, x) in b.iter().enumerate() {
                let e = match firsts.iter().position(|&f| b[f] == *x) {
                    Some(e) => e,
                    None => {
                        firsts.push(j);
                        firsts.len() - 1
                    }
                };
                elem_of_b.push(e);
            }
            a_in_b.extend(a.iter().map(|x| firsts.iter().position(|&f| b[f] == *x).unwrap_or(NOT_IN_B)));
            firsts.len()
        } else {
            let mut ids: HashMap<&T, usize> = HashMap::with_capacity(b.len());
            for x in b {
                let next = ids.len();
                elem_of_b.push(*ids.entry(x).or_insert(next));
            }
            a_in_b.extend(a.iter().map(|x| ids.get(x).copied().unwrap_or(NOT_IN_B)));
            ids.len()
        };
        let mut b2j_at = vec![0usize; distinct + 1];
        for &e in &elem_of_b {
            b2j_at[e + 1] += 1;
        }
        for e in 0..distinct {
            b2j_at[e + 1] += b2j_at[e];
        }
        let mut fill = b2j_at.clone();
        let mut b2j = vec![0usize; b.len()];
        for (j, &e) in elem_of_b.iter().enumerate() {
            b2j[fill[e]] = j;
            fill[e] += 1;
        }
        SequenceMatcher { a, b, b2j_at, b2j, a_in_b, matching_blocks: OnceCell::new(), opcodes: OnceCell::new() }
    }

    /// `bjunk.__contains__`: with `isjunk=None` nothing is junk.
    fn is_bjunk(&self, _elt: &T) -> bool {
        false
    }

    /// Python's `find_longest_match(alo, ahi, blo, bhi)`: the longest matching block in `a[alo:ahi]` and `b[blo:bhi]`;
    /// of the longest, the one that starts first in `a`, then first in `b`. `(alo, blo, 0)` when nothing matches.
    pub fn find_longest_match(&self, alo: usize, ahi: usize, blo: usize, bhi: usize) -> Match {
        let mut lengths = Lengths::new(self.b.len());
        self.longest(alo, ahi, blo, bhi, &mut lengths)
    }

    fn longest(&self, alo: usize, ahi: usize, blo: usize, bhi: usize, len: &mut Lengths) -> Match {
        let (a, b) = (self.a, self.b);
        let (mut besti, mut bestj, mut bestsize) = (alo, blo, 0usize);
        // find longest junk-free match
        for i in alo..ahi {
            let e = self.a_in_b[i];
            if e != NOT_IN_B {
                for &j in &self.b2j[self.b2j_at[e]..self.b2j_at[e + 1]] {
                    // a[i] matches b[j]
                    if j < blo {
                        continue;
                    }
                    if j >= bhi {
                        break;
                    }
                    let k = len.j2len[j] + 1; // j2lenget(j-1, 0) + 1
                    len.newj2len[j + 1] = k;
                    len.newset.push(j + 1);
                    if k > bestsize {
                        (besti, bestj, bestsize) = (i + 1 - k, j + 1 - k, k);
                    }
                }
            }
            len.next_row();
        }
        len.clear();
        // Extend the best by non-junk elements on each end.
        while besti > alo && bestj > blo && !self.is_bjunk(&b[bestj - 1]) && a[besti - 1] == b[bestj - 1] {
            (besti, bestj, bestsize) = (besti - 1, bestj - 1, bestsize + 1);
        }
        while besti + bestsize < ahi
            && bestj + bestsize < bhi
            && !self.is_bjunk(&b[bestj + bestsize])
            && a[besti + bestsize] == b[bestj + bestsize]
        {
            bestsize += 1;
        }
        // Suck up the matching junk on each side (there is none without a junk function).
        while besti > alo && bestj > blo && self.is_bjunk(&b[bestj - 1]) && a[besti - 1] == b[bestj - 1] {
            (besti, bestj, bestsize) = (besti - 1, bestj - 1, bestsize + 1);
        }
        while besti + bestsize < ahi
            && bestj + bestsize < bhi
            && self.is_bjunk(&b[bestj + bestsize])
            && a[besti + bestsize] == b[bestj + bestsize]
        {
            bestsize += 1;
        }
        Match { a: besti, b: bestj, size: bestsize }
    }

    fn blocks(&self) -> &[Match] {
        self.matching_blocks.get_or_init(|| {
            let (la, lb) = (self.a.len(), self.b.len());
            let mut len = Lengths::new(lb);
            let mut queue = vec![(0, la, 0, lb)];
            let mut matching_blocks = Vec::new();
            while let Some((alo, ahi, blo, bhi)) = queue.pop() {
                let x = self.longest(alo, ahi, blo, bhi, &mut len);
                let (i, j, k) = (x.a, x.b, x.size);
                // a[alo:i] vs b[blo:j] unknown, a[i:i+k] same as b[j:j+k], a[i+k:ahi] vs b[j+k:bhi] unknown
                if k > 0 {
                    matching_blocks.push(x);
                    if alo < i && blo < j {
                        queue.push((alo, i, blo, j));
                    }
                    if i + k < ahi && j + k < bhi {
                        queue.push((i + k, ahi, j + k, bhi));
                    }
                }
            }
            matching_blocks.sort();
            // Collapse adjacent blocks.
            let (mut i1, mut j1, mut k1) = (0, 0, 0);
            let mut non_adjacent = Vec::with_capacity(matching_blocks.len() + 1);
            for Match { a: i2, b: j2, size: k2 } in matching_blocks {
                if i1 + k1 == i2 && j1 + k1 == j2 {
                    k1 += k2;
                } else {
                    if k1 > 0 {
                        non_adjacent.push(Match { a: i1, b: j1, size: k1 });
                    }
                    (i1, j1, k1) = (i2, j2, k2);
                }
            }
            if k1 > 0 {
                non_adjacent.push(Match { a: i1, b: j1, size: k1 });
            }
            non_adjacent.push(Match { a: la, b: lb, size: 0 });
            non_adjacent
        })
    }

    /// Python's `get_matching_blocks()`: increasing in `a` and `b`, no two adjacent, ending with `(len(a), len(b), 0)`.
    pub fn get_matching_blocks(&self) -> Vec<Match> {
        self.blocks().to_vec()
    }

    /// Python's `get_opcodes()`: how to turn `a` into `b`.
    pub fn get_opcodes(&self) -> Vec<Opcode> {
        self.opcodes
            .get_or_init(|| {
                let (mut i, mut j) = (0, 0);
                let mut answer = Vec::new();
                for &Match { a: ai, b: bj, size } in self.blocks() {
                    let tag = if i < ai && j < bj {
                        "replace"
                    } else if i < ai {
                        "delete"
                    } else if j < bj {
                        "insert"
                    } else {
                        ""
                    };
                    if !tag.is_empty() {
                        answer.push((tag, i, ai, j, bj));
                    }
                    (i, j) = (ai + size, bj + size);
                    // the list of matching blocks ends with a sentinel of size 0
                    if size > 0 {
                        answer.push(("equal", ai, i, bj, j));
                    }
                }
                answer
            })
            .clone()
    }

    /// Python's `ratio()`: `2.0 * M / T`, 1.0 when both are empty. The same float as Python's.
    pub fn ratio(&self) -> f64 {
        let matches: usize = self.blocks().iter().map(|m| m.size).sum();
        calculate_ratio(matches, self.a.len() + self.b.len())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn chars(s: &str) -> Vec<char> {
        s.chars().collect()
    }

    #[test]
    fn python_doc_examples() {
        let (a, b) = (chars(" abcd"), chars("abcd abcd"));
        assert_eq!(SequenceMatcher::new(&a, &b).find_longest_match(0, 5, 0, 9), Match { a: 0, b: 4, size: 5 });
        let (a, b) = (chars("ab"), chars("c"));
        assert_eq!(SequenceMatcher::new(&a, &b).find_longest_match(0, 2, 0, 1), Match { a: 0, b: 0, size: 0 });
        let (a, b) = (chars("abxcd"), chars("abcd"));
        let blocks: Vec<(usize, usize, usize)> =
            SequenceMatcher::new(&a, &b).get_matching_blocks().iter().map(|m| (m.a, m.b, m.size)).collect();
        assert_eq!(blocks, [(0, 0, 2), (3, 2, 2), (5, 4, 0)]);
        let (a, b) = (chars("qabxcd"), chars("abycdf"));
        assert_eq!(
            SequenceMatcher::new(&a, &b).get_opcodes(),
            [
                ("delete", 0, 1, 0, 0),
                ("equal", 1, 3, 0, 2),
                ("replace", 3, 4, 2, 3),
                ("equal", 4, 6, 3, 5),
                ("insert", 6, 6, 5, 6)
            ]
        );
        let (a, b) = (chars("abcd"), chars("bcde"));
        assert_eq!(SequenceMatcher::new(&a, &b).ratio(), 0.75);
        let empty: Vec<char> = Vec::new();
        assert_eq!(SequenceMatcher::new(&empty, &empty).ratio(), 1.0);
        assert!(SequenceMatcher::new(&empty, &empty).get_opcodes().is_empty());
    }

    #[test]
    fn long_b_hashes_like_short_b() {
        let a: Vec<String> = "one two three four five six seven eight nine ten one two three four five six seven eight \
                              nine ten one two three four five six seven eight nine ten one"
            .split(' ')
            .map(str::to_string)
            .collect();
        let mut b = a.clone();
        b.swap(3, 17);
        b.remove(25);
        let sm = SequenceMatcher::new(&a, &b);
        let ops = sm.get_opcodes();
        assert_eq!(ops.first().map(|o| o.0), Some("equal"));
        let matched: usize = sm.get_matching_blocks().iter().map(|m| m.size).sum();
        assert_eq!(sm.ratio(), 2.0 * matched as f64 / (a.len() + b.len()) as f64);
    }
}
