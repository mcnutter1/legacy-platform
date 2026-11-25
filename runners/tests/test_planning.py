from __future__ import annotations

import copy

from legacy_runners.planning import ss
from legacy_runners.planning.projection import run_deterministic, run_montecarlo, run_stress

ZERO_RET = {"classes": {"cash": {"mean": 0.0, "sd": 0.0}, "us_equity": {"mean": 0.0, "sd": 0.0}}, "correlation": {}}

BASE = {
    "start_year": 2026, "end_year": 2030, "inflation": 0.0, "state": "NONE",
    "people": [{"id": "a", "birth_year": 1960, "retire_year": 2020, "death_age": 100}],
    "accounts": [{"id": "cash", "bucket": "cash", "balance": 100000, "allocation": {"cash": 1.0}}],
    "expenses": {"essential": 10000},
    "returns": ZERO_RET,
    "strategy": {"min_cash": 0},
}


def test_zero_return_projection_conserves_cash():
    res = run_deterministic(BASE)
    years = res["years"]
    assert [round(y["ending_cash"]) for y in years] == [90000, 80000, 70000, 60000, 50000]
    # Spending with no income comes straight out of cash: 10,000 a year.
    assert [round(y["cash_draw"]) for y in years] == [10000] * 5
    assert all(y["total_tax"] == 0 for y in years)
    assert res["summary"]["first_shortfall_year"] is None


def test_surplus_is_invested_and_funds_the_gap_before_social_security():
    data = copy.deepcopy(BASE)
    data["people"][0].update({"birth_year": 1970, "retire_year": 2028, "salary": 100000, "salary_growth": 0.0})
    data["accounts"][0]["balance"] = 0
    data["strategy"] = {"min_cash": 5000}
    res = run_deterministic(data)
    y = {r["year"]: r for r in res["years"]}
    # Working years: what's left after spending and taxes beyond the reserve goes to a taxable account, not cash.
    assert y[2026]["invested_surplus"] > 0
    assert y[2026]["ending_cash"] <= max(5000, 0.5 * (y[2026]["spending_total"] + y[2026]["payroll_tax"] + y[2026]["total_tax"])) + 1
    # Retired, no Social Security yet: spending is paid by selling those investments.
    assert y[2029]["wages"] == 0 and y[2029]["withdrawals"]["taxable"] > 0


def test_shortfall_detected_when_cash_runs_out():
    data = copy.deepcopy(BASE)
    data["expenses"]["essential"] = 30000
    res = run_deterministic(data)
    assert res["summary"]["first_shortfall_year"] == 2029


def test_bucket_reconciliation_every_year():
    data = copy.deepcopy(BASE)
    data["accounts"].append({"id": "ira", "bucket": "pretax", "owner": "a", "balance": 300000, "allocation": {"us_equity": 1.0}})
    data["accounts"].append({"id": "brk", "bucket": "taxable", "balance": 200000, "basis": 150000, "allocation": {"us_equity": 1.0}})
    res = run_deterministic(data)
    assert not [i for i in res["issues"] if i["code"] == "conservation"]


def test_rmd_starts_at_statutory_age():
    data = copy.deepcopy(BASE)
    data["people"][0]["birth_year"] = 1955  # RMD age 73 -> 2028
    data["accounts"].append({"id": "ira", "bucket": "pretax", "owner": "a", "balance": 265000, "allocation": {"cash": 1.0}})
    res = run_deterministic(data)
    by_year = {y["year"]: y["rmd"] for y in res["years"]}
    assert by_year[2027] == 0
    assert by_year[2028] == round(265000 / 26.5, 2)


def test_claim_factors():
    assert abs(ss.claim_factor(1960, 62 * 12) - 0.70) < 1e-9
    assert abs(ss.claim_factor(1960, 67 * 12) - 1.0) < 1e-9
    assert abs(ss.claim_factor(1960, 70 * 12) - 1.24) < 1e-9
    assert abs(ss.spousal_factor(1960, 62 * 12) - 0.325) < 1e-9


def test_survivor_takes_larger_benefit():
    data = copy.deepcopy(BASE)
    data["people"] = [
        {"id": "a", "birth_year": 1956, "retire_year": 2020, "death_age": 70, "ss_pia": 3000, "ss_claim_age": 67},
        {"id": "b", "birth_year": 1956, "retire_year": 2020, "death_age": 100, "ss_pia": 1000, "ss_claim_age": 67},
    ]
    res = run_deterministic(data)
    y = {r["year"]: r for r in res["years"]}
    # 2026: both alive and claimed (age 70; FRA 66+4m -> delayed credits). 2027: 'a' has died, survivor keeps the larger benefit.
    assert y[2027]["social_security"] >= 3000 * 12
    assert y[2027]["social_security"] < y[2026]["social_security"]


def test_montecarlo_seed_reproducible():
    data = copy.deepcopy(BASE)
    data["returns"] = {"classes": {"cash": {"mean": 0.03, "sd": 0.01}, "us_equity": {"mean": 0.07, "sd": 0.16}}, "correlation": {}}
    data["accounts"].append({"id": "brk", "bucket": "taxable", "balance": 200000, "allocation": {"us_equity": 1.0}})
    data["mc"] = {"paths": 200, "seed": 42}
    a, b = run_montecarlo(data), run_montecarlo(data)
    assert a["summary"] == b["summary"] and a["years"] == b["years"]
    data["mc"]["seed"] = 43
    c = run_montecarlo(data)
    assert c["years"] != a["years"]


def test_stress_scenarios_reduce_wealth():
    data = copy.deepcopy(BASE)
    data["inflation"] = 0.02
    data["returns"] = {"classes": {"cash": {"mean": 0.03, "sd": 0.01}, "us_equity": {"mean": 0.07, "sd": 0.16}}, "correlation": {}}
    data["accounts"].append({"id": "brk", "bucket": "taxable", "balance": 500000, "allocation": {"us_equity": 1.0}})
    res = run_stress(data)
    sc = {s["scenario"]: s for s in res["summary"]["scenarios"]}
    assert sc["early_losses"]["delta_vs_base"] < 0
    assert sc["high_inflation"]["delta_vs_base"] < 0


def test_plan_comparison_differs_only_by_explicit_change():
    a = copy.deepcopy(BASE)
    b = copy.deepcopy(BASE)
    b["expenses"]["essential"] = 12000
    ra, rb = run_deterministic(a), run_deterministic(b)
    assert ra["input_hash"] != rb["input_hash"]
    assert round(ra["years"][0]["ending_cash"] - rb["years"][0]["ending_cash"]) == 2000


def test_spousal_and_survivor_rules():
    # Spousal excess: 50% of 2,000 minus own 600 = 400, reduced 30% at 62 with FRA 67 (36 x 25/36% + 24 x 5/12%).
    assert abs(ss.spousal_excess(600, 2000, 1962, 62 * 12) - 400 * 0.65) < 1e-9
    assert ss.spousal_excess(1200, 2000, 1962, 67 * 12) == 0
    # Survivor at 60 gets 71.5%; at survivor FRA 100%.
    assert abs(ss.survivor_factor(1962, 60 * 12) - 0.715) < 1e-9
    assert ss.survivor_factor(1962, 67 * 12) == 1.0
    # Deceased claimed at 62 (70%): survivor at FRA receives the larger of that and 82.5% of PIA.
    assert abs(ss.survivor_benefit(2000, 1960, 62 * 12, 75 * 12, 1962, 67 * 12) - 1650) < 1e-9
    # Deceased delayed to 70 (124%): survivor at FRA inherits the delayed credits.
    assert abs(ss.survivor_benefit(2000, 1960, 70 * 12, 80 * 12, 1962, 67 * 12) - 2480) < 1e-9
    # Died at 64 before claiming: survivor amount is the PIA.
    assert ss.survivor_benefit(2000, 1960, 67 * 12, 64 * 12, 1962, 67 * 12) == 2000


def test_earnings_test_withholds_before_fra():
    # Born 1964 (FRA 67 in 2031), age 63 in 2027 earning 45,560: (45,560 - 25,560) / 2 = 10,000 withheld.
    assert ss.earnings_test_withholding(45560, 63 * 12, 1964, 2027, 1.0) == 10000
    assert ss.earnings_test_withholding(97920, 67 * 12, 1964, 2031, 1.0) == 10000
    assert ss.earnings_test_withholding(500000, 68 * 12, 1964, 2032, 1.0) == 0
    data = copy.deepcopy(BASE)
    data["people"] = [{"id": "a", "birth_year": 1964, "retire_year": 2029, "death_age": 90, "salary": 45560, "salary_growth": 0.0,
                       "ss_pia": 2000, "ss_claim_age": 62}]
    res = run_deterministic(data)
    y = {r["year"]: r for r in res["years"]}
    assert y[2027]["social_security"] == round(2000 * 12 * 0.7 - 10000, 2)
    assert y[2029]["social_security"] == round(2000 * 12 * 0.7, 2)
    assert any(i["code"] == "earnings_test" for i in res["issues"])


def test_retirement_analytics_answers_when_and_how_much():
    data = copy.deepcopy(BASE)
    data.update({"start_year": 2026, "end_year": 2070})
    data["people"] = [{"id": "a", "name": "Example", "birth_year": 1980, "retire_year": 2040, "death_age": 90, "salary": 100000, "salary_growth": 0.0,
                       "ss_pia": 2500, "ss_claim_age": 67}]
    data["accounts"] = [{"id": "cash", "bucket": "cash", "balance": 600000, "allocation": {"cash": 1.0}}]
    data["expenses"] = {"essential": 60000}
    data["events"] = [{"year": 2045, "kind": "inheritance", "amount": 100000, "label": "Example inheritance"}]
    s = run_deterministic(data)["summary"]
    kinds = {m["kind"] for m in s["milestones"]}
    assert {"retire", "social_security", "medicare", "rmd", "end_of_plan", "event"} <= kinds
    assert any(m["label"] == "Example inheritance" and m["year"] == 2045 for m in s["milestones"])
    opts = {o["shift"]: o for o in s["retirement_options"]}
    assert set(opts) == set(range(-5, 6))
    # Working longer never runs out sooner.
    assert (opts[5]["first_shortfall_year"] or 9999) >= (opts[-5]["first_shortfall_year"] or 9999)
    sus = s["sustainable_spending_real"]
    assert sus is not None and sus > 0
    # Spending at the sustainable level lasts to the end; 10% more does not.
    ok = copy.deepcopy(data)
    ok["expenses"]["essential"] = sus * 0.999
    assert run_deterministic(ok)["summary"]["first_shortfall_year"] is None
    over = copy.deepcopy(data)
    over["expenses"]["essential"] = sus * 1.1
    assert run_deterministic(over)["summary"]["first_shortfall_year"] is not None
    assert s["at_retirement"]["year"] == 2040
