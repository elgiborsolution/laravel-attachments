<?php

namespace ElgiborSolution\Attachments\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;

/** The model belongs to another tenant than the one the attachment would be stored in (HTTP 403). */
class TenantMismatch extends AuthorizationException {}
