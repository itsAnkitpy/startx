<?php

/**
 * Only the sentence a used or lapsed password link shows (module 10 step 4), in place of
 * "This password reset token is invalid." Laravel merges this over its own file, so every
 * other password message stays as it is.
 */
return [
    'token' => 'This link has already been used, or has run out. Press "Forgot password" on the sign-in page for a new one.',
];
