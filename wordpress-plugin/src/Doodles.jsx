/** Kleine handgezeichnete Elemente. Reine Zierde, daher für Screenreader versteckt. */
/** Marker-Strich: ungleich dick, mit rauer Kante. */
export const Stroke = ({ children }) => (
  <span class="stroke">{children}
    <svg viewBox="0 0 200 12" preserveAspectRatio="none" aria-hidden="true"><path d="M1 5.600L4 3.800 11 4.200 19 3.300 31 3.700 38 2.900 52 3.300 61 2.700 74 3.200 83 2.500 97 3 109 2.300 121 2.900 134 2.200 143 2.800 158 2.100 169 2.600 181 1.900 192 2.500 198 3.300 199 5.200 194 6.600 186 6.200 175 7.300 163 6.900 151 7.800 140 7.200 128 8.300 113 7.900 102 8.800 88 8.200 76 9.100 63 8.500 49 9.300 36 8.700 24 9.500 13 8.800 5 9.200 2 7.800Z" /></svg>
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
