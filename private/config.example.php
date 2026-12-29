<?php
// This directory must be outside every HTTP document root.
return [
    'fossbilling' => '/var/www/fossbilling',
    'email' => 'certificates@example.com',
    'accept_terms' => false, // Review the CA subscriber agreement before changing this.
    'staging' => true,       // false enables publicly trusted certificates
    'state' => '/var/lib/fossbilling-ssl',
];
