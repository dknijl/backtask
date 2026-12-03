; One eligible user and one active project. Workspace role is fixed and
; operations are serialized. count sums active team links granting this
; user this project. Direct admission includes a promotion. Explicit
; removal by an administrator and changes of workspace role are outside
; this transition system. 0 is the absence of a membership or direct grant.
(set-logic QF_LIA)
(declare-const count Int)
(declare-const direct Int)
(declare-const membership Int)
(declare-const team-owned Bool)
(declare-const team-role Int)
(declare-const direct-role Int)
(declare-const action Int)
(assert (and (>= count 0) (or (= team-role 5) (= team-role 15))
             (or (= direct-role 5) (= direct-role 15) (= direct-role 20))))
(define-fun admitted ((teams Int) (explicit Int)) Int
  (ite (> explicit 0) explicit (ite (> teams 0) team-role 0)))
(define-fun owned ((teams Int) (explicit Int)) Bool (and (= explicit 0) (> teams 0)))
(echo "unsat a new user with no grants has no project membership")
(push)
(assert (or (distinct (admitted 0 0) 0) (owned 0 0)))
(check-sat)
(pop)

; Assume agreement on a reachable prefix. Each action adds a new team link
; (1), removes a live link (2), or directly admits/promotes this user (3).
(assert (or (= direct 0) (= direct 5) (= direct 15) (= direct 20)))
(assert (= membership (admitted count direct)))
(assert (= team-owned (owned count direct)))
(assert (or (= action 1) (and (= action 2) (> count 0)) (= action 3)))
(define-fun next-count () Int (+ count (ite (= action 1) 1 (ite (= action 2) (- 1) 0))))
(define-fun next-direct () Int (ite (= action 3) direct-role direct))
; grant creates only missing memberships. release removes a team-owned
; membership only when no other link survives. Direct admission clears
; team ownership even when an active team had already admitted the user.
(define-fun create () Bool (and (= action 1) (= membership 0)))
(define-fun release () Bool (and (= action 2) (= count 1) team-owned))
(define-fun written-role () Int (ite (= action 3) direct-role (ite create team-role (ite release 0 membership))))
(define-fun written-owner () Bool (and (not (= action 3)) (not release) (or create team-owned)))
(echo "unsat every legal next operation preserves both effective role and ownership")
(push)
(assert (or (distinct written-role (admitted next-count next-direct))
            (distinct written-owner (owned next-count next-direct))))
(check-sat)
(pop)

(echo "sat revoking the final team can leave the user a project administrator")
(push)
(assert (and (= action 2) (= count 1) (= direct 20) (= written-role 20)))
(check-sat)
(pop)
