<?php

namespace App\Enums;

/** Stable names published by the API. Nothing is stored. */
enum PublicUpdateType: string
{
    case NEWS_PUBLISHED = 'news.published';
    case CHAMPIONSHIP_PUBLISHED = 'championship.published';
    case CATEGORY_PUBLISHED = 'category.published';
    case LEAGUE_RESULT_OFFICIALIZED = 'league.result_officialized';
    case CUP_RESULT_OFFICIALIZED = 'cup.result_officialized';
}
