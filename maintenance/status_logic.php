
<?php

function getEquipmentStatus($condition, $maintenance_status)
{
    return ($condition === 'Good' || $maintenance_status === 'Completed')
        ? 'available'
        : 'maintenance';
}
