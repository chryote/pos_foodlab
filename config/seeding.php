<?php

return [
    /*
     * Integer multiplier (>= 0) for development dummy data generation.
     *   0 = master data only (no transactional dummy data)
     *   1 = baseline dev dataset (~30 days ending today across 6 outlets)
     *   N = N * 30 days, N - 1 extra outlets, proportionally more staff,
     *       coupons, feedback, SCM activity, and payroll periods
     */
    'scale' => max(0, (int) env('DEV_SEED_SCALE', env('APP_ENV') === 'testing' ? 0 : 1)),
];
