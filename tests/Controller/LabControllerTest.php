<?php

namespace App\Tests\Controller;

use App\Entity\InvitationCode;
use App\Entity\Lab;
use App\Entity\Picture;
use App\Entity\TextObject;

class LabControllerTest extends AuthenticatedWebTestCase
{
    public function testCreateLab()
    {
        $this->client->request('POST', '/api/labs');
        $this->assertResponseIsSuccessful();

        $data = json_decode($this->client->getResponse()->getContent(), true);

        return $data['id'];
    }

    /**
     * @depends testCreateLab
     */
    public function testEditLab($labId)
    {
        $tmp['name'] = 'Edited Lab';
        $tmp['description'] = 'This is a new description';
        $data = json_encode($tmp);

        $this->client->request('PUT',
            '/api/labs/'.$labId,
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            $data
        );

        $this->assertResponseIsSuccessful();
    }

    /**
     * @depends testCreateLab
     */
    public function testLabInfoExposesShareFields($labId)
    {
        $this->client->request('GET', '/api/labs/info/'.$labId);
        $this->assertResponseIsSuccessful();

        $data = json_decode($this->client->getResponse()->getContent(), true);

        $this->assertSame('success', $data['status']);
        $this->assertArrayHasKey('shares', $data['data']);
        $this->assertIsArray($data['data']['shares']);

        // Every group of the current user is proposed as a scope of a rule,
        // with the labs of that group as possible targets
        $this->assertArrayHasKey('shareChoices', $data['data']);
        $this->assertIsArray($data['data']['shareChoices']);
        $this->assertNotEmpty($data['data']['shareChoices']);

        foreach ($data['data']['shareChoices'] as $choice) {
            $this->assertArrayHasKey('uuid', $choice['group']);
            $this->assertArrayHasKey('name', $choice['group']);
            $this->assertIsArray($choice['labs']);
            foreach ($choice['labs'] as $lab) {
                $this->assertArrayHasKey('id', $lab);
                $this->assertArrayHasKey('name', $lab);
                $this->assertNotEquals($labId, $lab['id']);
            }
        }
    }

    /**
     * @depends testCreateLab
     */
    public function testEditLabSharesAreValidatedAtomically($labId)
    {
        $payload = [
            'name' => 'Edited Lab',
            'description' => 'This is a new description',
            'version' => '1',
            'scripttimeout' => '300',
            'timer' => '0',
            'shares' => [
                ['sharedWith' => 123456789, 'group' => 'does-not-exist'],
            ],
        ];

        $this->client->request(
            'PUT',
            '/api/labs/test/'.$labId,
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($payload)
        );

        $data = json_decode($this->client->getResponse()->getContent(), true);

        $this->assertSame('error', $data['status']);
        $this->assertNotEmpty($data['errors']);

        // The rejection is atomic: not a single rule has been written
        $this->client->request('GET', '/api/labs/info/'.$labId);
        $info = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame([], $info['data']['shares']);

        // A rule is accepted even though the shared lab is available in no
        // group: only the target lab has to belong to the group, which is what
        // allows the shared lab to stay hidden from its members
        $choice = null;
        foreach ($info['data']['shareChoices'] as $candidate) {
            if (!empty($candidate['labs'])) {
                $choice = $candidate;
                break;
            }
        }
        $this->assertNotNull($choice, 'The user owns at least one group with a shareable lab.');

        $payload['shares'] = [
            ['sharedWith' => $choice['labs'][0]['id'], 'group' => $choice['group']['uuid']],
        ];
        $this->client->request(
            'PUT',
            '/api/labs/test/'.$labId,
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($payload)
        );

        $data = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('success', $data['status']);

        $this->client->request('GET', '/api/labs/info/'.$labId);
        $info = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertCount(1, $info['data']['shares']);
        $this->assertSame($choice['labs'][0]['id'], $info['data']['shares'][0]['sharedWith']);
        $this->assertSame($choice['group']['uuid'], $info['data']['shares'][0]['group']);

        // An empty list is a valid payload (all rules removed)
        $payload['shares'] = [];
        $this->client->request(
            'PUT',
            '/api/labs/test/'.$labId,
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($payload)
        );

        $data = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('success', $data['status']);
    }

    /**
     * @depends testCreateLab
     */
    public function testAddDeviceToLab($labId)
    {
        // The endpoint copies an existing device, so the payload is built
        // from a real virtual device (with hypervisor, OS and flavor)
        $this->client->request('GET', '/api/devices');
        $this->assertResponseIsSuccessful();
        $devices = json_decode($this->client->getResponse()->getContent(), true);

        $source = null;
        foreach ($devices as $device) {
            if (1 === ($device['virtuality'] ?? null)
                && !empty($device['hypervisor'])
                && !empty($device['operatingSystem'])
                && !empty($device['flavor'])
            ) {
                $source = $device;
                break;
            }
        }
        $this->assertNotNull($source, 'A virtual device with hypervisor, operating system and flavor must exist');

        $device = [
            'id' => $source['id'],
            'name' => 'test-device',
            'brand' => $source['brand'] ?? '',
            'model' => $source['model'] ?? '',
            'type' => $source['type'],
            'virtuality' => $source['virtuality'],
            'hypervisor' => $source['hypervisor']['id'],
            'operatingSystem' => $source['operatingSystem']['id'],
            'flavor' => $source['flavor']['id'],
            'networkInterfaces' => [],
            'editorData' => ['x' => 0, 'y' => 0],
            'isTemplate' => 0,
        ];

        $this->client->request('POST',
            '/api/labs/'.$labId.'/devices',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($device)
        );

        $this->assertResponseIsSuccessful();

        $data = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertArrayHasKey('id', $data, 'The device must have been created');

        $this->client->request('DELETE', '/api/devices/'.$data['id']);

        $this->assertResponseIsSuccessful();
    }

    public function testCloneLab()
    {
        $this->client->request('POST', '/api/labs');
        $this->assertResponseIsSuccessful();
        $source = json_decode($this->client->getResponse()->getContent(), true);
        $sourceId = $source['id'];

        $this->client->request('PUT', '/api/labs/'.$sourceId, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'name' => 'Clone source lab',
            'description' => "## Sujet d'origine",
        ]));
        $this->assertResponseIsSuccessful();

        // Link a practical subject to the source lab
        $this->client->request('POST', '/api/practical-subjects', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'name' => 'Sujet partagé',
            'description' => 'Contenu partagé',
        ]));
        $this->assertResponseIsSuccessful();
        $subjectId = json_decode($this->client->getResponse()->getContent(), true)['id'];
        $this->client->request('POST', '/api/labs/'.$sourceId.'/practical-subjects/'.$subjectId);
        $this->assertResponseIsSuccessful();

        $this->client->request('POST', '/api/labs/'.$sourceId.'/createcopy/', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['name' => 'Clone dest lab']));
        $this->assertResponseIsSuccessful();
        $clone = json_decode($this->client->getResponse()->getContent(), true);
        $cloneId = $clone['id'];

        // The clone is a different lab with its own identity
        $this->assertNotSame($sourceId, $cloneId);
        $this->assertNotSame($source['uuid'], $clone['uuid']);

        $this->client->request('GET', '/api/labs/'.$cloneId);
        $this->assertResponseIsSuccessful();
        $cloneData = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('Clone dest lab', $cloneData['name']);
        $this->assertSame("## Sujet d'origine", $cloneData['description']);
        // The practical subject is shared between the two labs, not duplicated
        $this->assertCount(1, $cloneData['practicalSubjects']);
        $this->assertSame($subjectId, $cloneData['practicalSubjects'][0]['id']);

        // The clone is independent from the original lab
        $this->client->request('PUT', '/api/labs/'.$cloneId, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'name' => 'Clone modifié',
            'description' => 'Description du clone',
        ]));
        $this->assertResponseIsSuccessful();

        $this->client->request('GET', '/api/labs/'.$sourceId);
        $this->assertResponseIsSuccessful();
        $sourceData = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('Clone source lab', $sourceData['name']);
        $this->assertSame("## Sujet d'origine", $sourceData['description']);

        // Cleanup
        $this->client->request('DELETE', '/api/labs/'.$cloneId);
        $this->assertResponseIsSuccessful();
        $this->client->request('DELETE', '/api/practical-subjects/'.$subjectId);
        $this->assertResponseIsSuccessful();
        $this->client->request('DELETE', '/api/labs/'.$sourceId);
        $this->assertResponseIsSuccessful();
    }

    /**
     * The sandbox "Modify" action relies on createcopy to duplicate the whole
     * lab content: the browser no longer re-creates text objects and pictures
     * itself before calling the endpoint, so the backend must copy them.
     */
    public function testCloneLabCopiesTextObjectsAndPictures()
    {
        $this->client->request('POST', '/api/labs');
        $this->assertResponseIsSuccessful();
        $sourceId = json_decode($this->client->getResponse()->getContent(), true)['id'];

        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $source = $entityManager->getRepository(Lab::class)->find($sourceId);

        $textObject = new TextObject();
        $textObject->setName('Imported note');
        $textObject->setType('text');
        $textObject->setData('Note content');
        $source->addTextobject($textObject);
        $entityManager->persist($textObject);

        $picture = new Picture();
        $picture->setName('Imported topology');
        $picture->setType('image/png');
        $picture->setMap('topology');
        $picture->setHeight(42);
        $picture->setWidth(24);
        $picture->setData('binary-picture-data');
        $source->addPicture($picture);
        $entityManager->persist($picture);

        $entityManager->flush();
        $sourceTextObjectId = $textObject->getId();
        $sourcePictureId = $picture->getId();

        $this->client->request('POST', '/api/labs/'.$sourceId.'/createcopy/', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['name' => 'Clone with content']));
        $this->assertResponseIsSuccessful();
        $cloneId = json_decode($this->client->getResponse()->getContent(), true)['id'];

        $entityManager->clear();
        $clone = $entityManager->getRepository(Lab::class)->find($cloneId);

        $this->assertCount(1, $clone->getTextobjects());
        $cloneTextObject = $clone->getTextobjects()->first();
        $this->assertNotSame($sourceTextObjectId, $cloneTextObject->getId());
        $this->assertSame('Imported note', $cloneTextObject->getName());
        $this->assertSame('Note content', $cloneTextObject->getData());

        $this->assertCount(1, $clone->getPictures());
        $clonePicture = $clone->getPictures()->first();
        $this->assertNotSame($sourcePictureId, $clonePicture->getId());
        $this->assertSame('Imported topology', $clonePicture->getName());
        $clonePictureData = $clonePicture->getData();
        if (is_resource($clonePictureData)) {
            $clonePictureData = stream_get_contents($clonePictureData);
        }
        $this->assertSame('binary-picture-data', $clonePictureData);

        // Cleanup
        $this->client->request('DELETE', '/api/labs/'.$cloneId);
        $this->assertResponseIsSuccessful();
        $this->client->request('DELETE', '/api/labs/'.$sourceId);
        $this->assertResponseIsSuccessful();
    }

    /**
     * A user logged in with an invitation code (ROLE_GUEST) must be able to
     * open the practical subjects of its lab, just like any other user.
     */
    public function testGuestWithCodeCanViewPracticalSubject()
    {
        // An administrator creates a lab with a practical subject
        $this->client->request('POST', '/api/labs');
        $this->assertResponseIsSuccessful();
        $labId = json_decode($this->client->getResponse()->getContent(), true)['id'];

        $this->client->request('PUT', '/api/labs/'.$labId, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'name' => 'Guest practical subject lab',
        ]));
        $this->assertResponseIsSuccessful();

        $this->client->request('POST', '/api/practical-subjects', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'name' => 'Sujet visible par les invités',
            'description' => 'Contenu du sujet',
        ]));
        $this->assertResponseIsSuccessful();
        $subjectId = json_decode($this->client->getResponse()->getContent(), true)['id'];

        $this->client->request('POST', '/api/labs/'.$labId.'/practical-subjects/'.$subjectId);
        $this->assertResponseIsSuccessful();

        // An invitation code is created for this lab
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $guest = new InvitationCode();
        $guest->setCode(strtoupper(bin2hex(random_bytes(4))));
        $guest->setMail('guest-'.bin2hex(random_bytes(3)).'@localhost');
        $guest->setLab($entityManager->getRepository(Lab::class)->find($labId));
        $guest->setExpiryDate(new \DateTimeImmutable('tomorrow 00:00'));
        $entityManager->persist($guest);
        $entityManager->flush();

        // The guest logs in with the code and must be able to open the subject
        $this->client->loginUser($guest, 'default');

        $this->client->request('GET', '/labs/'.$labId.'/subject/'.$subjectId);
        $this->assertResponseIsSuccessful();
        // The guest really lands on the subject page (and is not silently
        // redirected to its lab page by the access denied handler)
        $this->assertSame('/labs/'.$labId.'/subject/'.$subjectId, $this->client->getRequest()->getPathInfo());
        $this->assertStringContainsString('Contenu du sujet', $this->client->getResponse()->getContent());

        // Cleanup as administrator
        $this->client->request('GET', '/logout');
        $this->logIn();

        $this->client->request('DELETE', '/api/practical-subjects/'.$subjectId);
        $this->assertResponseIsSuccessful();
        $this->client->request('DELETE', '/api/labs/'.$labId);
        $this->assertResponseIsSuccessful();
    }

    /**
     * @depends testCreateLab
     */
    public function testDeleteLab($labId)
    {
        $this->client->followRedirects();
        $crawler = $this->client->request('GET', '/admin/labs/'.$labId.'/delete');
        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $crawler->filter('.flash-notice.alert-success')->count());

        // api side
        $this->client->request('POST', '/api/labs');
        $this->assertResponseIsSuccessful();

        $data = json_decode($this->client->getResponse()->getContent(), true);

        $this->client->request('DELETE', '/api/labs/'.$data['id']);
        $this->assertResponseIsSuccessful();
    }
}
