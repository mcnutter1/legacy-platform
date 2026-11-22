/** Parses the earnings table copied from ssa.gov ("Work year · Taxed Social Security earnings · Taxed Medicare earnings"). Multi-year summary rows are skipped. */
export function parseEarnings(text: string): Record<string, number> {
  const out: Record<string, number> = {};
  for (const line of text.split(/\r?\n/)) {
    const m = line.match(/^\s*(19[5-9]\d|20\d\d)(?![\d-])\s*[\t ,|]*\$?\s*([\d,]+(?:\.\d+)?)/);
    if (m) out[m[1]!] = Number(m[2]!.replace(/,/g, ''));
  }
  return out;
}
