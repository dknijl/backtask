; z3 tests/formal/document_routes.smt2
; A finite list of linked project IDs uses their database sort order. Distinct
; UUIDs are represented by positive integer ranks; zero represents no result.
; "live" includes the actor's live workspace and project memberships, matching
; workspace foreign keys, an active project/link/page/asset, and page_view.
; pin = 0 is a legacy workspace upload; scope = 0 is workspace-wide search.
(set-logic QF_LIA)
(declare-const route Int)
(declare-const pin Int)
(declare-const scope Int)
(declare-const workspace-role Int)
(declare-const project-role Int)
(declare-const live Bool)
(declare-const owner Bool)
(declare-const public-page Bool)
(declare-const guest-read Bool)
(define-fun role ((r Int)) Bool (or (= r 5) (= r 15) (= r 20)))
(assert (and (> route 0) (>= pin 0) (>= scope 0)
             (role workspace-role) (role project-role)))
(define-fun policy () Bool
  (or owner (and public-page (or guest-read (> (ite (< workspace-role project-role) workspace-role project-role) 5)))))
(define-fun query-reader () Bool
  (or owner (and public-page (or guest-read (and (>= workspace-role 15) (>= project-role 15))))))
(define-fun eligible () Bool
  (and live query-reader (or (= pin 0) (= pin route)) (or (= scope 0) (= scope route))))

(echo "unsat effective role agrees with the two membership checks")
(push)
(assert (distinct policy query-reader))
(check-sat)
(pop)

(echo "unsat an eligible result cannot bypass the live grant, policy, pin, or requested project")
(push)
(assert (and eligible (or (not live) (not policy)
  (and (> pin 0) (distinct pin route)) (and (> scope 0) (distinct scope route)))))
(check-sat)
(pop)

(echo "sat the premises allow a visible document")
(push)
(assert eligible)
(check-sat)
(pop)

; Relational meaning of row_number() over (partition by attachment_id order
; by project_id) = 1 AFTER restriction. Induct over one attachment's links.
; Hypothesis: previous is zero iff the visited prefix has no eligible row;
; otherwise it is a granted witness no greater than every eligible prefix row.
(define-fun choose ((previous Int) (candidate Int) (ok Bool)) Int
  (ite (and ok (or (= previous 0) (< candidate previous))) candidate previous))
(declare-const previous Int)
(declare-const witness Int)
(declare-const prefix-has-row Bool)
(assert (and (>= previous 0) (= (> previous 0) prefix-has-row)))
(define-fun next () Int (choose previous route eligible))

(echo "unsat base and induction step for existence on any finite number of links")
(push)
(assert (or (distinct (choose 0 route false) 0)
            (distinct (> next 0) (or prefix-has-row eligible))))
(check-sat)
(pop)

(echo "unsat the chosen route is always a previously granted or newly eligible witness")
(push)
(assert (and (> next 0) (not (or (and prefix-has-row (= next previous)) (and eligible (= next route))))))
(check-sat)
(pop)

(echo "unsat induction step for minimum eligible rank")
(push)
(assert (=> prefix-has-row (<= previous witness)))
(assert (or (and prefix-has-row (> next witness)) (and eligible (> next route))))
(check-sat)
(pop)

(echo "sat revoking one grant can change the chosen URL while preserving the file's visibility")
(push)
; Two links to a workspace upload. Recompute after revoking just link 1.
(assert (= (choose (choose 0 1 true) 2 true) 1))
(assert (= (choose (choose 0 1 false) 2 true) 2))
(check-sat)
(pop)
