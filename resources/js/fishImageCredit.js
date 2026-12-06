const bundledRabbitfishImages = {
  natural: '1a3ec0c2c9d48b802e9c8353bca2ae80a7d935d78f0bfe7bb6e853dbe579fbf0',
  external: '9252b0437801ffe277de8e0646e01a0bc6316ed56173b976c9e31d37534e8968',
  internal: 'ad34a530487e5155de9286079320d0a2b3c00ba2656cd9b6c1392fb79d805567',
};

export function imageCredit(manifest, layer) {
  const recorded = manifest.assetProvenance?.[layer];
  const original = manifest.species?.slug === 'rabbitfish' && manifest.assetRecords?.[layer]?.sha256 === bundledRabbitfishImages[layer];
  const declaredIllustration = ['Hand-drawn or digital illustration', 'AI-assisted or AI-generated illustration'].includes(recorded?.creationMethod);
  return {
    source: recorded?.source || (original ? 'AquaDissect Rabbitfish package v1.0.0' : 'Not recorded'),
    creationMethod: recorded?.creationMethod || (original ? 'Project-generated educational illustration. The original package does not identify a generator.' : 'Not recorded'),
    illustration: original || declaredIllustration,
  };
}
