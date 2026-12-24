<?php
namespace block_quilombolab\privacy;

/** O pedido ao WordPress é feito e declarado por local_quilombolab. */
class provider implements \core_privacy\local\metadata\null_provider {
    public static function get_reason(): string {
        return 'privacy:metadata';
    }
}
