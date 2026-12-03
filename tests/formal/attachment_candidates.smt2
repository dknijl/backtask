; Model one normalized name or body. For a literal substring match, "before"
; and "after" are the witness to that match. "left" and "right" factor the
; query at ANY of the three-codepoint windows the accelerator samples.
(set-logic QF_SLIA)
(declare-const before String)
(declare-const after String)
(declare-const left String)
(declare-const right String)
(declare-const gram String)
(define-fun term () String (str.++ left gram right))
(define-fun field () String (str.++ before term after))
(assert (= (str.len gram) 3))
(echo "unsat a sampled trigram of a literal match occurs in the containing field")
(push)
(assert (not (str.contains field gram)))
(check-sat)
(pop)

; The DB-layer contract is that every live file has a key and every matching
; clean file contains all its sampled trigrams in the postings. Dirty files
; are included independently of their postings. The earlier query-plan probe
; can see any population, including stale or duplicate key entries.
(declare-const dirty Bool)
(declare-const postings-match Bool)
(declare-const exact-match Bool)
(declare-const probe-population Int)
(declare-const enabled Bool)
(declare-const allowed Bool)
(assert (>= probe-population 0))
(assert (=> (and exact-match (not dirty)) postings-match))
(define-fun candidate () Bool (or dirty postings-match))
(define-fun probe () Int (ite (> probe-population 129) 129 probe-population))
(define-fun admitted () Bool (or (not enabled) (> probe 128) candidate))
(define-fun result () Bool (and admitted exact-match allowed))
(echo "unsat the bounded probe and full-scan fallback preserve every allowed exact match")
(push)
(assert (distinct result (and exact-match allowed)))
(check-sat)
(pop)

(echo "sat a trigram candidate can fail the exact substring test")
(push)
; For abcdef, the beginning, middle, and end samples are abc, bcd, def.
(assert (and (str.contains "def bcd abc" "abc") (str.contains "def bcd abc" "bcd")
             (str.contains "def bcd abc" "def") (not (str.contains "def bcd abc" "abcdef"))))
(check-sat)
(pop)
