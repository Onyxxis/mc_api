<?php

namespace App\Enums;

/** Permissions individuelles d'un employé (cahier des charges §3.3). Le propriétaire les possède toutes. */
enum Permission: string
{
    case SalesCreate = 'sales.create';
    case TransfersCreate = 'transfers.create';
    case SalesView = 'sales.view';          // consulter ses propres ventes et bilans
    case SalesEdit = 'sales.edit';          // modifier/annuler ses propres ventes
    case TransfersEdit = 'transfers.edit';  // modifier/annuler ses propres transferts
    case ProductsView = 'products.view';
    case ProductsManage = 'products.manage';

    /** @return list<self> */
    public static function defaults(): array
    {
        return [self::SalesCreate, self::TransfersCreate, self::ProductsView];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $p) => $p->value, self::cases());
    }
}
