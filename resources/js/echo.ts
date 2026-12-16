import { configureEcho } from '@laravel/echo-react';

configureEcho({
    broadcaster: 'reverb',
    // Admin private channels are authorised with the admin session.
    authEndpoint: '/admin/broadcasting/auth',
});
