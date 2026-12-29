/** Kleine handgezeichnete Elemente. Reine Zierde, daher für Screenreader versteckt. */
export const Squiggle = ({ children }) => (
  <span class="squiggle">{children}
    <svg viewBox="0 0 120 12" preserveAspectRatio="none" aria-hidden="true"><path d="M2 7.5C10 2 17 2.500 24 6.500S39 11 47 6.500 62 2.200 70 6 86 10.800 94 6.200 110 3 118 6.500" /></svg>
  </span>
);

export const Flea = ({ happy }) => (
  <svg class={`flea ${happy ? "happy" : ""}`} viewBox="0 0 120 96" aria-hidden="true">
    <path class="leg" d="M42 70C36 74 35 82 28 85M58 74C57 80 60 85 54 90M76 71C88 66 98 72 95 82 93 88 99 91 105 89" />
    <path class="leg" d="M40 27C37 17 31 13 24 13M53 23C54 13 50 8 45 5" />
    <path class="body" d="M30 48C28 32 41 21 58 22 79 22 96 34 96 52 96 68 80 77 61 76 43 76 32 65 30 48Z" />
    <path class="shine" d="M64 32C73 33 81 38 84 45M80 60C76 65 70 67 64 67" />
    <ellipse class="eye" cx="43" cy="45" rx="3.200" ry="4.200" /><ellipse class="eye" cx="59" cy="44" rx="3.200" ry="4.200" />
    <path class="mouth" d={happy ? "M43 55C46 62 56 62 59 54" : "M46 57C49 59 53 59 56 57"} />
    <circle class="cheek" cx="36" cy="54" r="3.500" /><circle class="cheek" cx="67" cy="53" r="3.500" />
  </svg>
);
