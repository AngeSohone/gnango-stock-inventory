<?php

declare(strict_types=1);

namespace Gnango\Marketing\Domain;

enum PostStatus: string
{
    case DRAFT = 'draft';
    case SCHEDULED = 'scheduled';
    case PUBLISHED = 'published';
    case PARTIAL = 'partial'; // on one network, refused on the other
    case FAILED = 'failed';
}
