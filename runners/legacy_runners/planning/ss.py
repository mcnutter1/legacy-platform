"""Social Security claiming adjustments and RMD tables (planning approximations, documented per function)."""
from __future__ import annotations

# IRS Uniform Lifetime Table (Reg. 1.401(a)(9)-9(c), effective 2022).
UNIFORM_LIFETIME = {
    72: 27.4, 73: 26.5, 74: 25.5, 75: 24.6, 76: 23.7, 77: 22.9, 78: 22.0, 79: 21.1, 80: 20.2, 81: 19.4, 82: 18.5, 83: 17.7,
    84: 16.8, 85: 16.0, 86: 15.2, 87: 14.4, 88: 13.7, 89: 12.9, 90: 12.2, 91: 11.5, 92: 10.8, 93: 10.1, 94: 9.5, 95: 8.9,
    96: 8.4, 97: 7.8, 98: 7.3, 99: 6.8, 100: 6.4, 101: 6.0, 102: 5.6, 103: 5.2, 104: 4.9, 105: 4.6, 106: 4.3, 107: 4.1,
    108: 3.9, 109: 3.7, 110: 3.5, 111: 3.4, 112: 3.3, 113: 3.1, 114: 3.0, 115: 2.9, 116: 2.8, 117: 2.7, 118: 2.5, 119: 2.3, 120: 2.0,
}


def rmd_start_age(birth_year: int) -> int:
    """SECURE 2.0: 73 for those born 1951-1959, 75 for 1960 or later."""
    if birth_year <= 1950:
        return 72
    return 73 if birth_year <= 1959 else 75


def rmd_divisor(age: int) -> float:
    return UNIFORM_LIFETIME.get(min(age, 120), 2.0)


def fra_months(birth_year: int) -> int:
    """Full retirement age in months (SSA): 66 for 1943-54, +2 months/yr 1955-59, 67 for 1960+."""
    if birth_year <= 1954:
        return 66 * 12
    if birth_year >= 1960:
        return 67 * 12
    return 66 * 12 + (birth_year - 1954) * 2


def claim_factor(birth_year: int, claim_age_months: int) -> float:
    """Retirement benefit as a fraction of PIA: 5/9% per month for the first 36 early months, 5/12% beyond;
    delayed retirement credits of 2/3% per month (8%/yr) up to age 70."""
    fra = fra_months(birth_year)
    claim = max(62 * 12, min(70 * 12, claim_age_months))
    if claim < fra:
        early = fra - claim
        return 1 - (min(early, 36) * 5 / 900) - (max(0, early - 36) * 5 / 1200)
    return 1 + (claim - fra) * (2 / 300)


def spousal_factor(birth_year: int, claim_age_months: int) -> float:
    """Spousal benefit fraction of the worker's PIA (max 50%): 25/36% per month first 36 early months, 5/12% beyond; no delayed credits."""
    fra = fra_months(birth_year)
    claim = max(62 * 12, min(fra, claim_age_months))
    early = fra - claim
    return 0.5 * (1 - (min(early, 36) * 25 / 3600) - (max(0, early - 36) * 5 / 1200))


def spousal_excess(own_pia: float, worker_pia: float, birth_year: int, claim_age_months: int) -> float:
    """Monthly spousal top-up: (50% of the worker's PIA - own PIA), reduced for claiming before FRA (POMS RS 00615.020)."""
    excess = max(0.0, 0.5 * worker_pia - own_pia)
    return excess * spousal_factor(birth_year, claim_age_months) / 0.5


def survivor_fra_months(birth_year: int) -> int:
    """Survivor full retirement age: 66 for 1945-56, +2 months/yr 1957-61, 67 for 1962+ (SSA survivor FRA table)."""
    if birth_year <= 1956:
        return 66 * 12
    if birth_year >= 1962:
        return 67 * 12
    return 66 * 12 + (birth_year - 1956) * 2


def survivor_factor(birth_year: int, age_months: int) -> float:
    """Widow(er) benefit as a fraction of the 100% survivor amount: 71.5% at 60 rising linearly to 100% at survivor FRA."""
    fra = survivor_fra_months(birth_year)
    m = max(60 * 12, min(fra, age_months))
    return 0.715 + 0.285 * (m - 720) / max(1, fra - 720)


def survivor_benefit(dec_pia: float, dec_birth_year: int, dec_claim_months: int, dec_death_months: int,
                     surv_birth_year: int, surv_start_months: int) -> float:
    """Monthly survivor benefit. A deceased who claimed early leaves the larger of their benefit or 82.5% of PIA (RIB-LIM);
    one who delayed leaves the benefit with delayed credits; one who died before claiming leaves PIA (plus credits earned
    to the month of death after FRA). Reduced if the survivor starts before survivor FRA."""
    if dec_pia <= 0:
        return 0.0
    fra = fra_months(dec_birth_year)
    if dec_claim_months <= dec_death_months:
        dec_benefit = dec_pia * claim_factor(dec_birth_year, dec_claim_months)
    else:
        dec_benefit = dec_pia * (claim_factor(dec_birth_year, dec_death_months) if dec_death_months > fra else 1.0)
    sf = survivor_factor(surv_birth_year, surv_start_months)
    if dec_benefit >= dec_pia:
        return dec_benefit * sf
    return min(dec_pia * sf, max(dec_benefit, 0.825 * dec_pia))


# Retirement earnings test exempt amounts (SSA, oact/cola/rtea.html): (years before FRA, year reaching FRA).
EARNINGS_TEST = {2026: (24480.0, 65160.0), 2027: (25560.0, 67920.0)}


def earnings_test_withholding(wages: float, age_months_end: int, birth_year: int, year: int, wage_index: float) -> float:
    """Annual benefit withheld for earnings above the exempt amount: $1 per $2 before the FRA year, $1 per $3 in it.
    Amounts after the latest published year are indexed by `wage_index`. Withheld benefits are credited back at FRA
    by SSA (adjustment of the reduction factor); the projection conservatively ignores that recredit."""
    fra = fra_months(birth_year)
    fra_year = birth_year + fra // 12
    if wages <= 0 or year > fra_year or age_months_end >= fra + 12:
        return 0.0
    base_year = min(max(EARNINGS_TEST), max(min(EARNINGS_TEST), year))
    low, high = EARNINGS_TEST[base_year]
    if year == fra_year:
        return max(0.0, wages - high * wage_index) / 3
    return max(0.0, wages - low * wage_index) / 2
