<?php

namespace Model\ReviseFeedback;

use Model\DataAccess\AbstractDaoObjectStruct;
use Model\DataAccess\IDaoStruct;

class FeedbackStruct extends AbstractDaoObjectStruct implements IDaoStruct
{

    public int $id_job;

    public string $password;

    public int $revision_number;

    public string $feedback;
}