<?php

return [
    // Never leak internal transport route names (e.g. Zernio) into client-side HTML via @routes (Q6-NEW-001).
    'except' => [
        '*zernio*',
    ],
];
