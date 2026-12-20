<?php
/* Copyright (C) 2026		Kevin Bataille		<kevin.bataille@cyanet.fr>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Contract tests for the thirdparty write and read surfaces (issue #44).
 *
 * A consumer that mirrors a billing identity must read back every field it
 * wrote. The round trips below simulate the API flow without a database:
 * validate and normalize the payload with RestplusResourceInput, assign the
 * values on a stdClass mock shaped like a fetched Societe, then serialize.
 */
final class ThirdpartyContractTest extends TestCase
{
	private RestplusSerializer $serializer;

	protected function setUp(): void
	{
		$this->serializer = new RestplusSerializer();
	}

	/**
	 * Build a stdClass mock with the given properties.
	 *
	 * @param array<string,mixed> $properties
	 */
	private function mock(array $properties): stdClass
	{
		$object = new stdClass();
		foreach ($properties as $name => $value) {
			$object->$name = $value;
		}
		return $object;
	}

	/**
	 * Assign normalized input values on the mock, like the API class does on Societe.
	 *
	 * @param array<string,mixed> $header
	 */
	private function assign(stdClass $thirdparty, array $header): void
	{
		foreach ($header as $field => $value) {
			$thirdparty->$field = $value;
			if ($field === 'nom') {
				// Societe::create reads name first, so both twins must carry the new value.
				$thirdparty->name = $value;
			}
		}
	}

	public function testCreateRoundTripReadsBackEveryMirrorableField(): void
	{
		$payload = [
			'nom' => 'ACME Corp',
			'name_alias' => 'ACME',
			'email' => 'contact@acme.example',
			'phone' => '+33100000000',
			'address' => '1 rue de la Paix',
			'zip' => '75001',
			'town' => 'Paris',
			'country_id' => 1,
			'tva_intra' => 'FR12345678901',
			'ref_ext' => 'EXT-ACME-1',
			'client' => 1,
			'fournisseur' => 0,
			'code_client' => 'C-ACME',
		];

		$input = RestplusResourceInput::thirdparty();
		$this->assertSame([], $input->collectErrors($payload));

		// The provider stores the record and fetches it back. A fetched Societe
		// carries both name twins and both country twins. The date twin is
		// date_creation only: core sets no datec property on Societe.
		$stored = $this->mock(['id' => 7, 'date_creation' => '2026-01-05 10:00:00', 'country_code' => 'FR']);
		$this->assign($stored, $input->normalizeHeader($payload));

		$out = $this->serializer->serializeThirdparty($stored);

		$this->assertSame('ACME Corp', $out['nom']);
		$this->assertSame('ACME Corp', $out['name']);
		$this->assertSame('ACME', $out['name_alias']);
		$this->assertSame('contact@acme.example', $out['email']);
		$this->assertSame('+33100000000', $out['phone']);
		$this->assertSame('1 rue de la Paix', $out['address']);
		$this->assertSame('75001', $out['zip']);
		$this->assertSame('Paris', $out['town']);
		$this->assertSame(1, $out['country_id']);
		$this->assertSame('FR', $out['country_code']);
		$this->assertSame('FR12345678901', $out['tva_intra']);
		$this->assertSame('EXT-ACME-1', $out['ref_ext']);
		$this->assertSame(1, $out['client']);
		$this->assertSame(0, $out['fournisseur']);
		$this->assertSame('C-ACME', $out['code_client']);
		$this->assertSame('2026-01-05T10:00:00Z', $out['date_creation']);
	}

	public function testListRoundTripIncludesMirrorableFields(): void
	{
		$thirdparty = $this->mock([
			'id' => 7,
			'nom' => 'ACME Corp',
			'name' => 'ACME Corp',
			'address' => '1 rue de la Paix',
			'zip' => '75001',
			'town' => 'Paris',
			'country_id' => 1,
			'country_code' => 'FR',
			'tva_intra' => 'FR12345678901',
			'ref_ext' => 'EXT-ACME-1',
			'code_client' => 'C-ACME',
			'date_creation' => '2026-01-05 10:00:00',
		]);

		$out = $this->serializer->serializeThirdpartyList([$thirdparty]);

		$this->assertSame('1 rue de la Paix', $out[0]['address']);
		$this->assertSame('FR', $out[0]['country_code']);
		$this->assertSame('FR12345678901', $out[0]['tva_intra']);
		$this->assertSame('EXT-ACME-1', $out[0]['ref_ext']);
		$this->assertSame('C-ACME', $out[0]['code_client']);
		$this->assertSame('2026-01-05T10:00:00Z', $out[0]['date_creation']);
	}

	public function testUpdateRoundTripEchoesTheCompleteRecord(): void
	{
		// The record already exists with billing fields the update does not touch.
		$stored = $this->mock([
			'id' => 7,
			'nom' => 'ACME Corp',
			'name' => 'ACME Corp',
			'email' => 'contact@acme.example',
			'address' => '1 rue de la Paix',
			'zip' => '75001',
			'town' => 'Paris',
			'country_id' => 1,
			'country_code' => 'FR',
			'tva_intra' => 'FR12345678901',
			'ref_ext' => 'EXT-ACME-1',
			'code_client' => 'C-ACME',
			'date_creation' => '2026-01-05 10:00:00',
		]);

		$payload = ['town' => 'Lyon', 'zip' => '69001', 'code_client' => 'C-ACME-2'];
		$input = RestplusResourceInput::thirdparty();
		$this->assertSame([], $input->collectUpdateErrors($payload));
		$this->assign($stored, $input->normalizeHeader($payload));

		$out = $this->serializer->serializeThirdparty($stored);

		// Updated fields read back, untouched fields still read back.
		$this->assertSame('Lyon', $out['town']);
		$this->assertSame('69001', $out['zip']);
		$this->assertSame('C-ACME-2', $out['code_client']);
		$this->assertSame('1 rue de la Paix', $out['address']);
		$this->assertSame('FR12345678901', $out['tva_intra']);
		$this->assertSame('EXT-ACME-1', $out['ref_ext']);
		$this->assertSame('2026-01-05T10:00:00Z', $out['date_creation']);
	}

	public function testNameAliasSatisfiesTheMandatoryNomOnCreate(): void
	{
		$input = RestplusResourceInput::thirdparty();

		$errors = $input->collectErrors(['name' => 'ACME Corp']);

		$this->assertSame([], $errors);
		$header = $input->normalizeHeader(['name' => 'ACME Corp']);
		$this->assertSame(['nom' => 'ACME Corp'], $header);
	}

	public function testNameAliasAcceptedOnUpdate(): void
	{
		$input = RestplusResourceInput::thirdparty();

		$this->assertSame([], $input->collectUpdateErrors(['name' => 'ACME Corp']));
		$this->assertSame(['nom' => 'ACME Corp'], $input->normalizeHeader(['name' => 'ACME Corp']));
	}

	public function testNameAliasAndNomTogetherAreRejected(): void
	{
		// One value, two keys. Silently picking one would hide a consumer bug.
		$input = RestplusResourceInput::thirdparty();

		$errors = $input->collectErrors(['nom' => 'ACME Corp', 'name' => 'ACME Corp']);

		$this->assertContains("Fields 'nom' and 'name' are aliases, send only one", $errors);
	}

	public function testCountryCodeAcceptedOnWrite(): void
	{
		// Core resolves country_code to country_id on POST /thirdparties. The
		// module accepts the same core-compatible name.
		$input = RestplusResourceInput::thirdparty();

		$this->assertSame([], $input->collectErrors(['nom' => 'ACME Corp', 'country_code' => 'FR']));
		$this->assertSame([], $input->collectUpdateErrors(['country_code' => 'FR']));
		$this->assertSame(['country_code' => 'FR'], $input->normalizeHeader(['country_code' => 'FR']));
	}

	public function testMissingFieldsAreOmittedFromTheResponse(): void
	{
		// A specimen object may not carry every property. Inventing keys would break strict consumers.
		$thirdparty = $this->mock(['id' => 7, 'nom' => 'ACME Corp']);

		$out = $this->serializer->serializeThirdparty($thirdparty);

		$this->assertSame(['id', 'nom'], array_keys($out));
	}

	public function testUnknownFieldsRemainRejected(): void
	{
		$input = RestplusResourceInput::thirdparty();

		$this->assertContains("Unknown field 'bogus'", $input->collectErrors(['nom' => 'ACME Corp', 'bogus' => 1]));
		$this->assertContains("Unknown field 'bogus'", $input->collectUpdateErrors(['bogus' => 1]));
	}
}
